<?php

use HScript\Template\View;

$module = 'Account';
require_once('module/admin/setup.php');

require_once 'module/hsid/pages.php';
hsIdPanel('admin');
View::showPage();

?>