<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 ZEDD
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

// Private server classes the public API of Nextcloud 33 still refers to: for psalm only.

namespace OC\Hooks {
	interface Emitter {
		public function listen($scope, $method, callable $callback);

		public function removeListener($scope = null, $method = null, ?callable $callback = null);
	}
}

namespace {
	class OC {
		public static string $configDir = '';
	}
}
