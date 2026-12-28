<?php

use HScript\Update\ConfiguratorCsrf;

require_once('module/_config/password.php');

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && isset_IN('out'))
{
	try { ConfiguratorCsrf::consume($_POST['csrf'] ?? ''); }
	catch (Throwable)
	{
		$cfgSecurity->audit('logout', 'failed', $cfgClientIp, array('reason' => 'csrf'));
		addMsg(cfg_t('configurator.common.the_form_session_expired_try_again'), true);
		goToURL($_cfg['cfg_link']);
	}
	$cfgSecurity->audit('logout', 'success', $cfgClientIp);
	resetSessionSafely();
	goToURL($_cfg['cfg_link']);
}

if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST' && isset_IN('bLogin'))
{
	try { ConfiguratorCsrf::consume($_POST['csrf'] ?? ''); }
	catch (Throwable)
	{
		$cfgSecurity->audit('login', 'failed', $cfgClientIp, array('reason' => 'csrf'));
		addMsg(cfg_t('configurator.login.the_form_session_expired_try_signing_in_again'), true);
		goToURL($_cfg['cfg_link'] . '?login');
	}
	if (cfgPasswordVerify(_IN('pass'), $pass, $_GS['domain']))
	{
		if (cfgPasswordNeedsRehash($pass) && !cfgPasswordReplace($pass, _IN('pass')))
			$cfgSecurity->audit('password_rehash', 'failed', $cfgClientIp, array('reason' => 'write'));
		startSessionSafely(true);
		$_SESSION['cfg_logged'] = hash('sha256', $pass);
		$cfgSecurity->audit('login', 'success', $cfgClientIp);
		goToURL($_cfg['cfg_link']);
	}
	else
	{
		$cfgSecurity->audit('login', 'failed', $cfgClientIp, array('reason' => 'password'));
		addMsg(cfg_t('configurator.login.wrong_password'), true);
	}
}

include('module/_config/_header.php');

?>

<div class="flex min-h-screen">
	<section class="relative z-10 flex w-full flex-col justify-between bg-white p-6 dark:bg-[#0A0A0A] sm:p-12 lg:w-1/2">
		<div class="mb-10 flex items-center justify-between gap-4">
			<a href="?login" class="group flex items-center gap-3 text-2xl font-bold tracking-tight text-brand dark:text-white">
				<span class="flex h-10 w-10 items-center justify-center rounded-lg border-[2.5px] border-brand bg-transparent text-brand transition-transform group-hover:scale-105 dark:border-white dark:text-white">
					<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="4" stroke-linecap="round" stroke-linejoin="round" class="h-5 w-5" aria-hidden="true"><path d="M6 3v18"/><path d="M18 3v18"/><path d="M6 12h12"/></svg>
				</span>
				<span class="-ml-1">Script</span>
			</a>
			<div class="flex items-center gap-2">
				<details class="relative" hx-boost="false">
					<summary class="flex h-10 cursor-pointer list-none items-center gap-2 rounded-full border border-black/5 bg-black/[0.03] px-3 text-sm font-extrabold text-brand transition hover:bg-black/[0.06] focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-blue-500/20 dark:border-white/10 dark:bg-white/[0.05] dark:text-white dark:hover:bg-white/10">
						<i class="fa-solid fa-globe text-gray-400 dark:text-gray-300" aria-hidden="true"></i><?php echo strtoupper($_SESSION['cfg_lang']); ?>
					</summary>
					<div class="absolute right-0 top-full z-50 mt-2 min-w-32 overflow-hidden rounded-lg border border-gray-100 bg-white p-1 shadow-xl dark:border-gray-800 dark:bg-[#1A1A1A]">
						<?php foreach ($cfgLanguages as $lang) { ?>
							<form method="post" action="?login" hx-boost="false"><input type="hidden" name="cfg_preference" value="lang"><input type="hidden" name="value" value="<?php echo htmlspecialchars($lang, ENT_QUOTES, 'UTF-8'); ?>"><input type="hidden" name="return_section" value="login"><input type="hidden" name="csrf" value="<?php echo htmlspecialchars(ConfiguratorCsrf::token(), ENT_QUOTES, 'UTF-8'); ?>"><button type="submit" class="flex w-full items-center justify-between gap-4 rounded-md px-3 py-2 text-left text-sm font-bold text-brand transition hover:bg-gray-50 dark:text-white dark:hover:bg-[#202020]"><span><?php echo strtoupper($lang); ?></span><?php if ($_SESSION['cfg_lang'] === $lang) { ?><i class="fa-solid fa-check text-blue-500" aria-hidden="true"></i><?php } ?></button></form>
						<?php } ?>
					</div>
				</details>
				<form method="post" action="?login" hx-boost="false"><input type="hidden" name="cfg_preference" value="theme"><input type="hidden" name="value" value="<?php echo $cfgNextTheme; ?>"><input type="hidden" name="return_section" value="login"><input type="hidden" name="csrf" value="<?php echo htmlspecialchars(ConfiguratorCsrf::token(), ENT_QUOTES, 'UTF-8'); ?>"><button type="submit" class="flex h-10 w-10 items-center justify-center rounded-full border border-transparent text-brand transition hover:border-black/10 hover:bg-black/5 focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-blue-500/20 dark:text-white dark:hover:border-white/10 dark:hover:bg-white/5" aria-label="<?php echo cfg_t('configurator.common.toggle_theme'); ?>">
					<i class="fa-solid fa-moon block text-lg dark:!hidden" aria-hidden="true"></i><i class="fa-solid fa-sun !hidden text-lg text-yellow-400 dark:!block" aria-hidden="true"></i>
				</button></form>
			</div>
		</div>

		<div class="mx-auto my-auto w-full max-w-md">
			<span class="text-xs font-extrabold uppercase tracking-wider text-blue-600 dark:text-blue-400">H-Script Configurator</span>
			<h1 class="mt-2 text-3xl font-bold text-brand dark:text-white"><?php echo cfg_t('configurator.login.configurator_sign_in'); ?></h1>
			<p class="mb-8 mt-3 font-medium leading-7 text-gray-500 dark:text-gray-400"><?php echo cfg_t('configurator.login.sign_in_to_manage_installation_and_system_settings'); ?></p>
			<form method="post" class="space-y-5">
				<input type="hidden" name="csrf" value="<?php echo htmlspecialchars(ConfiguratorCsrf::token(), ENT_QUOTES, 'UTF-8'); ?>">
				<label class="block"><span class="mb-2 block text-sm font-bold text-brand dark:text-gray-200"><?php echo cfg_t('configurator.common.password'); ?></span><input name="pass" value="" type="password" autocomplete="current-password" placeholder="••••••••" required autofocus class="<?php echo $cfgInputClass; ?> !rounded-2xl px-5 py-4"></label>
				<button class="<?php echo $cfgButtonClass; ?> w-full !rounded-2xl py-4" name="bLogin" value="1" type="submit"><i class="fa-solid fa-right-to-bracket" aria-hidden="true"></i><?php echo cfg_t('configurator.login.sign_in'); ?></button>
			</form>
		</div>

		<div class="mt-10 text-center text-sm font-medium text-gray-400">&copy; <?php echo date('Y'); ?> H-Script CMS</div>
	</section>

	<aside class="relative hidden w-1/2 flex-col items-center justify-center overflow-hidden bg-brand p-12 lg:flex">
		<div class="relative z-10 max-w-lg text-center">
			<div class="mx-auto mb-8 flex h-20 w-20 items-center justify-center rounded-3xl border border-white/20 bg-white/10 text-white shadow-2xl"><i class="fa-solid fa-shield-halved text-4xl" aria-hidden="true"></i></div>
			<h2 class="mb-6 text-4xl font-bold text-white"><?php echo cfg_t('configurator.login.system_access'); ?></h2>
			<p class="text-xl font-medium leading-relaxed text-gray-400"><?php echo cfg_t('configurator.login.the_configurator_controls_database_connectivity_installation_and_updates_access'); ?></p>
		</div>
	</aside>
</div>

<?php

include('module/_config/_footer.php');
	
?>
