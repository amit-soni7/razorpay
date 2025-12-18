<?php

/**
 * @file index.php
 * 
 * Copyright (c) 2020-2030 openjournaltheme.com
 * Copyright (c) 2020-2030 openjournaltheme team
 * 
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

require_once(__DIR__ . '/vendor/autoload.php');
require_once(__DIR__ . '/RazorPayForm.inc.php');
require_once(__DIR__ . '/RazorPayPlugin.inc.php');

return new \APP\plugins\paymethod\razorpay\RazorPayPlugin();
