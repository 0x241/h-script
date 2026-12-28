<?php

use HScript\Template\View;

$_auth = 1;
require_once('module/auth.php');

$owner = _uid();
View::setPage('list', $owner > 0 ? $db->fetchIDRows($db->select(
    'Opers', 'oID, ocID, oSum', 'ouID=?d and oOper=? and oState=3',
    array($owner, 'CASHOUT'), 'oID desc', 10
), false, 'oID') : []);

View::showPage();
