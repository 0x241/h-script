<?php

namespace HScript\Security;

/** One attempt per pending YM authorization, including an invalid return. */
final class OAuthState
{
	public static function consume(mixed $returnedState): bool
	{
		$pendingState = $_SESSION['_ym_oauth_state'] ?? null;
		unset($_SESSION['_ym_oauth_state']);
		return is_array($pendingState) && is_string($returnedState)
			&& (int)($pendingState['expires'] ?? 0) >= time()
			&& hash_equals((string)($pendingState['token'] ?? ''), $returnedState);
	}
}
