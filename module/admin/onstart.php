<?php

use HScript\Template\View;
use HScript\Telemetry\CollectorMode;
use HScript\Application;
use HScript\Security\IntegrityStateRepository;
use HScript\Security\SessionCsrf;
use HScript\Update\SchemaVersion;

global $self_category, $admin_modules;
$self_category = '';
$self_admin_title = '';
$admin_modules = array();
foreach ($_rwlinks as $m => $r)
{
	if (empty($r['admin']))
		continue;
	if ((int)($r['admin_level'] ?? 90) > (int)($_user['uLevel'] ?? 0))
		continue;
	if (
		!empty($r['collector_only'])
		&& !CollectorMode::enabled($_cfg, (string)($_GS['domain'] ?? ''))
	)
		continue;
	$admin_title = is_string($r['admin']) ? $r['admin'] : $m;
	$category = isset($r['category']) ? $r['category'] : '';
	if (!$category)
	{
		$s = explode('/', $admin_title, 2);
		if (isset($s[1]) && $s[1])
		{
			$category = $s[0];
			$admin_title = $s[1];
		}
	}
	View::prepVal($category, 3);
	View::prepVal($admin_title, 3);
	if ($m == $_GS['module'])
	{
		$self_category = $category;
		$self_admin_title = $admin_title;
	}
	if ($admin_title != '-')
		$admin_modules[$category][$admin_title] = $m;
}

$admin_module_lookup = array();
foreach ($admin_modules as $category => $modules)
	foreach ($modules as $title => $module)
		$admin_module_lookup[$module] = array(
			'module' => $module,
			'title' => $title,
			'category' => $category
		);

$admin_legacy_pins = !$is_admin_impersonation && is_array($_SESSION['_admin_pins'] ?? null) ? $_SESSION['_admin_pins'] : [];
$admin_pinned_ids = HScript\Navigation\MenuPins::get($db, _uid(), 'admin', array_keys($admin_module_lookup), $admin_legacy_pins);
$pin_action = $_GS['module'] === 'admin' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
	? (string)($_POST['pin_action'] ?? '') : '';
$pin_module = (string)($_POST['pin_item'] ?? '');

if (in_array($pin_action, array('pin', 'unpin'), true) && !SessionCsrf::validRequest($_POST['session_csrf'] ?? null))
{
	http_response_code(403);
	exit;
}
if (in_array($pin_action, ['pin','unpin'], true))
	$admin_pinned_ids = HScript\Navigation\MenuPins::change($db, _uid(), 'admin', array_keys($admin_module_lookup), $pin_action, $pin_module, $admin_legacy_pins);
unset($_SESSION['_admin_pins']);

$admin_pinned_modules = array();
foreach ($admin_pinned_ids as $module)
	if (isset($admin_module_lookup[$module]))
		$admin_pinned_modules[] = $admin_module_lookup[$module];

$admin_pinned_ids = array_column($admin_pinned_modules, 'module');
$admin_unpinned_modules = array();
foreach ($admin_modules as $category => $modules)
	foreach ($modules as $title => $module)
		if (!in_array($module, $admin_pinned_ids, true))
			$admin_unpinned_modules[$category][$title] = $module;

View::setPage('up_category', $self_category);
View::setPage('up_title', $self_admin_title);
View::setPage('up_modules', isset($admin_modules[$self_category]) ? $admin_modules[$self_category] : array());
View::setPage('admin_modules', $admin_modules);
View::setPage('admin_unpinned_modules', $admin_unpinned_modules);
View::setPage('admin_pinned_ids', $admin_pinned_ids);
View::setPage('admin_pinned_modules', $admin_pinned_modules);

$installedSchemaVersion = (string)($_cfg['Const_SchemaVersion'] ?? '');
$installedApplicationVersion = (string)($_cfg['Const_AppVersion'] ?? '');
View::setPage('needupdatedb', (
	!SchemaVersion::isValid($installedSchemaVersion)
	|| $installedSchemaVersion !== Application::schemaVersion()
	|| !SchemaVersion::isValid($installedApplicationVersion)
	|| $installedApplicationVersion !== Application::version()
));

$adminIntegrityAlert = false;
try
{
	$adminIntegrityState = (new IntegrityStateRepository(dirname(__DIR__, 2)))->get();
	$adminIntegrityAlert = ($adminIntegrityState['status'] ?? '') === 'completed'
		&& (int)($adminIntegrityState['counts']['critical'] ?? 0) > 0;
}
catch (Throwable $exception) { error_log('Admin integrity alert unavailable: ' . $exception->getMessage()); }
View::setPage('integrityalert', $adminIntegrityAlert);

?>
