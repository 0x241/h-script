<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

// Independent of the documentation. One harmless submission per controller,
// plus the distinct guard paths on mixed routes. No payment or upload payload.
$cases = array();
foreach (array(
	'system/admin/setup_main', 'system/admin/setup_sec', 'system/admin/setup_ui', 'system/admin/setup_mail',
	'cron/admin/setup', 'news/admin/news', 'news/admin/setup', 'account/admin/user', 'account/admin/user2',
	'account/admin/setup', 'balance/admin/setup', 'refsys/admin/setup', 'calendar/admin/day',
	'depo/admin/plan', 'depo/admin/setup', 'depo/admin/stat', 'faq/admin/faq', 'faq/admin/setup',
	'message/admin/setup', 'tickets/admin/setup', 'sms/admin/setup', 'review/admin/review',
	'review/admin/setup', 'confirm/admin/setup', 'captcha/setup',
) as $name)
	$cases[$name] = array(90, 'form', $name . '_frm_btn');
foreach (array('account', 'account/change_pass', 'balance/wallets') as $name)
	$cases[$name] = array(1, 'form', $name . '_frm_btn');
foreach (array('account/reset_pass', 'account/change_mail', 'review', 'confirm') as $name)
	$cases[$name] = array(0, 'form', $name . '_frm_btn');

return $cases + array(
	'cabinet' => array(1, 'pin'),
	'admin' => array(90, 'pin'),
	'system' => array(0, 'preference', 'system_frm_btn'),
	'system/admin/setup_api' => array(90, 'form', 'api_settings_btnsave'),
	'system/admin/setup_telemetry' => array(99, 'form', 'telemetry_settings_btnsave'),
	'system/admin/setup_collector' => array(99, 'form', 'collector_token_create_btncreate'),
	'translations/admin' => array(90, 'form', 'translations_btnsave'),
	'news/admin/newses' => array(90, 'bulk', 'News'),
	'news/admin/upload' => array(90, 'editor'),
	'account/register' => array(0, 'form', 'register_frm_btn'),
	'account/login' => array(0, 'form', 'logout_btnlogout'),
	'account/admin/users' => array(90, 'form', 'users_filter_btn'),
	'balance/oper' => array(1, 'financial-receipt', 'add_btn'),
	'balance/admin/curr' => array(90, 'form', 'add_btn'),
	'balance/admin/opers' => array(70, 'financial-bulk', 'balance/admin/opers_frm_btndel'),
	'balance/admin/oper' => array(71, 'financial', 'add_btn'),
	'balance/admin/ym_api_token' => array(90, 'oauth'),
	'calendar/admin/days' => array(90, 'bulk', 'Calend'),
	'depo/depo' => array(1, 'financial', 'new_btn'),
	'depo/admin/depos' => array(90, 'form', 'deps_filter_btn'),
	'depo/admin/depo' => array(90, 'financial', 'new_btn'),
	'depo/admin/charge' => array(90, 'financial-bulk', null),
	'faq/admin/faqs' => array(90, 'bulk', 'FAQ'),
	'message/show' => array(1, 'message', 'message/show_frm_btnreply'),
	'message/admin/messages' => array(90, 'bulk', 'Msg'),
	'message/admin/message' => array(90, 'message', 'message/admin/message_frm_btnreply'),
	'sms/admin' => array(90, 'bulk', 'Jobs'),
	'sms/admin/send' => array(90, 'form', 'sms/admin/send_frm_btnsend'),
	'review/admin' => array(90, 'bulk', 'Review'),
	'tickets' => array(1, 'ticket-list'),
	'tickets/ticket' => array(1, 'ticket-receipt'),
	'tickets/newticket' => array(1, 'ticket-create'),
	'tickets/admin' => array(50, 'ticket-list'),
	'tickets/admin/ticket' => array(50, 'ticket-receipt'),
);
