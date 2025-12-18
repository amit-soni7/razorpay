<?php

/**
 * @file plugins/paymethod/razorpay/RazorPayForm.inc.php
 *
 * Copyright (c) 2020-2030 openjournaltheme.com
 *
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

namespace APP\plugins\paymethod\razorpay;

use APP\core\Request;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\form\Form;
use PKP\payment\PaymentManager;
use PKP\payment\QueuedPayment;
use PKP\payment\QueuedPaymentDAO;
use Throwable;

class RazorPayForm extends Form
{
    protected RazorPayPlugin $plugin;

    protected QueuedPayment $queuedPayment;

    public function __construct(RazorPayPlugin $plugin, QueuedPayment $queuedPayment)
    {
        $this->plugin = $plugin;
        $this->queuedPayment = $queuedPayment;
        parent::__construct(null);
    }

    /**
     * @copydoc Form::display()
     */
    public function display($request = null, $template = null)
    {
        /** @var Request $request */
        if ($this->queuedPayment->getType() === PaymentManager::PAYMENT_TYPE_PUBLICATION) {
            $user = Registry::get('user');
            if ($user) {
                $this->queuedPayment->setUserId($user->getId());
                $queuedPaymentDao = DAORegistry::getDAO('QueuedPaymentDAO'); /** @var QueuedPaymentDAO $queuedPaymentDao */
                $queuedPaymentDao->updateObject($this->queuedPayment->getId(), $this->queuedPayment);
            }
        }

        $templateMgr = \APP\template\TemplateManager::getManager($request);
        try {
            $amount = (float) $this->queuedPayment->getAmount() * 100;

            $journal = $request->getJournal();
            $api = $this->plugin->getApi($journal->getId());
            $order = $api->order->create([
                'amount' => $amount,
                'currency' => $this->queuedPayment->getCurrencyCode(),
            ]);

            $templateMgr->assign([
                'key_id' => $this->plugin->getSetting($journal->getId(), 'key_id'),
                'amount' => $amount,
                'currency' => $this->queuedPayment->getCurrencyCode(),
                'order_id' => $order->id,
                'name' => $journal->getLocalizedName(),
                'callback_url' => $request->url(null, 'payment', 'plugin', [$this->plugin->getName(), 'return'], ['queuedPaymentId' => $this->queuedPayment->getId()]),
                'cancel_url' => $request->url(null, 'index'),
            ]);

            $templateMgr->display($this->plugin->getTemplateResource('paymentForm.tpl'));
        } catch (Throwable $th) {
            error_log('RazorPay transaction exception: ' . $th->getMessage());
            $templateMgr->assign('messageTranslated', 'A transaction error occurred. Please contact the journal manager for details.');
            $templateMgr->display('frontend/pages/message.tpl');
        }
    }
}
