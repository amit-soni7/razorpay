<?php

/**
 * @file plugins/paymethod/razorpay/RazorPayPlugin.inc.php
 *
 * Copyright (c) 2020-2030 openjournaltheme.com
 *
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

namespace APP\plugins\paymethod\razorpay;

use APP\core\Application;
use APP\core\Request;
use APP\template\TemplateManager;
use Illuminate\Support\Collection;
use PKP\components\forms\context\PKPPaymentSettingsForm;
use PKP\db\DAORegistry;
use PKP\plugins\Hook;
use PKP\plugins\PaymethodPlugin;
use PKP\security\Validation;
use PKP\core\Registry;
use Razorpay\Api\Api;

class RazorPayPlugin extends PaymethodPlugin
{
    /**
     * @copydoc Plugin::getName
     */
    public function getName()
    {
        return 'RazorPay';
    }

    /**
     * @copydoc Plugin::getDisplayName
     */
    public function getDisplayName()
    {
        return 'RazorPay Payment Plugin';
    }

    /**
     * @copydoc Plugin::getDescription
     */
    public function getDescription()
    {
        return 'Payments will be processed using the RazorPay service.';
    }

    /**
     * @copydoc Plugin::register()
     *
     * @param null|mixed $mainContextId
     */
    public function register($category, $path, $mainContextId = null)
    {
        if (!parent::register($category, $path, $mainContextId)) {
            return false;
        }

        $this->addLocaleData();
        Hook::add('Form::config::before', $this->addSettings(...));

        return true;
    }

    /**
     * Add settings to the payments form
     *
     * @param string $hookName
     * @param \PKP\components\forms\FormComponent $form
     */
    public function addSettings($hookName, $form)
    {
        if ($form->id !== PKPPaymentSettingsForm::FORM_PAYMENT_SETTINGS) {
            return;
        }

        $context = Application::get()->getRequest()->getContext();
        if (!$context) {
            return;
        }

        $groupId = 'razorpay';

        $form->addGroup([
            'id' => $groupId,
            'label' => $this->getDisplayName(),
            'showWhen' => 'paymentsEnabled',
        ])
            ->addField(new \PKP\components\forms\FieldText('key_id', [
                'label' => 'Key Id',
                'value' => $this->getSetting($context->getId(), 'key_id'),
                'groupId' => $groupId,
            ]))
            ->addField(new \PKP\components\forms\FieldText('key_secret', [
                'label' => 'Key Secret',
                'value' => $this->getSetting($context->getId(), 'key_secret'),
                'groupId' => $groupId,
            ]));
    }

    /**
     * @copydoc PaymethodPlugin::saveSettings()
     */
    public function saveSettings(string $hookName, array $args)
    {
        $illuminateRequest = $args[0]; /** @var \Illuminate\Http\Request $illuminateRequest */
        $request = $args[1]; /** @var Request $request */
        $updatedSettings = $args[3]; /** @var Collection $updatedSettings */

        $allParams = $illuminateRequest->input();
        $saveParams = [];
        foreach ($allParams as $param => $val) {
            switch ($param) {
                case 'key_id':
                case 'key_secret':
                    $saveParams[$param] = (string) $val;
                    break;
            }
        }

        $contextId = $request->getContext()->getId();
        foreach ($saveParams as $param => $val) {
            $this->updateSetting($contextId, $param, $val);
            $updatedSettings->put($param, $val);
        }
    }

    /**
     * @copydoc PaymethodPlugin::getPaymentForm()
     */
    public function getPaymentForm($context, $queuedPayment)
    {
        if (!$this->isConfigured($context)) {
            return null;
        }

        return new RazorPayForm($this, $queuedPayment);
    }

    /**
     * @copydoc PaymethodPlugin::isConfigured()
     */
    public function isConfigured($context)
    {
        if (!$context) {
            return false;
        }

        if ($this->getSetting($context->getId(), 'key_id') === '') {
            return false;
        }

        if ($this->getSetting($context->getId(), 'key_secret') === '') {
            return false;
        }

        return true;
    }

    /**
     * @copydoc PaymethodPlugin::handle()
     */
    public function handle($args, $request)
    {
        /** @var Request $request */
        $journal = $request->getJournal();
        $queuedPaymentDao = DAORegistry::getDAO('QueuedPaymentDAO'); /** @var \PKP\payment\QueuedPaymentDAO $queuedPaymentDao */

        try {
            $queuedPaymentId = (int) $request->getUserVar('queuedPaymentId');
            $queuedPayment = $queuedPaymentDao->getById($queuedPaymentId);

            if ($queuedPayment && !Validation::isLoggedIn()) {
                $userDao = DAORegistry::getDAO('UserDAO'); /** @var \PKP\user\UserDAO $userDao */
                $user = $userDao->getById($queuedPayment->getUserId());
                Registry::set('user', $user);
            }

            if (!$queuedPayment) {
                throw new \Exception("Invalid queued payment ID {$queuedPaymentId}!");
            }

            if ($error = $request->getUserVar('error')) {
                $description = array_key_exists('description', $error) ? $error['description'] : 'Payment failed';
                throw new \Exception($description);
            }

            $api = $this->getApi($journal->getId());
            $attributes = [
                'razorpay_signature' => (string) $request->getUserVar('razorpay_signature'),
                'razorpay_payment_id' => (string) $request->getUserVar('razorpay_payment_id'),
                'razorpay_order_id' => (string) $request->getUserVar('razorpay_order_id')
            ];
            $api->utility->verifyPaymentSignature($attributes);

            $paymentManager = Application::get()->getPaymentManager($journal);
            $paymentManager->fulfillQueuedPayment($request, $queuedPayment, $this->getName());
            $request->redirectUrl($queuedPayment->getRequestUrl());
        } catch (\Throwable $th) {
            error_log('RazorPay transaction exception: ' . $th->getMessage());
            $templateMgr = TemplateManager::getManager($request);
            $templateMgr->assign('messageTranslated', 'A transaction error occurred. Please contact the journal manager for details.');
            $templateMgr->display('frontend/pages/message.tpl');
        }
    }

    public function getContextSpecificPluginVersionFile()
    {
        return $this->getPluginPath() . '/version.xml';
    }

    public function getPluginVersion()
    {
        \import('lib.pkp.classes.site.VersionCheck');
        $version = \VersionCheck::parseVersionXML($this->getContextSpecificPluginVersionFile());

        return $version['release'];
    }

    public function getApi(?int $contextId = null): Api
    {
        if ($contextId === null) {
            $contextId = $this->getCurrentContextId();
        }

        return new Api(
            $this->getSetting($contextId, 'key_id'),
            $this->getSetting($contextId, 'key_secret')
        );
    }
}
