<?php

/**
 * Maps container environment variables onto Kirby config options.
 *
 * Kirby has no native support for environment based configuration, so the
 * image provides this translation layer. It lives outside `/app` on purpose:
 * downstream images replace `site/config/config.php` with their own file and
 * can still pull the environment defaults in with a single `require`.
 *
 *     <?php
 *     return array_replace_recursive(
 *         require '/usr/local/share/kirby/env-options.php',
 *         ['smartypants' => true]
 *     );
 *
 * Only variables that are actually set end up in the returned array, so
 * anything left untouched keeps Kirby's own default. `KIRBY_OPTIONS_JSON` is
 * the escape hatch for options that have no dedicated variable; it is merged
 * last and therefore wins.
 *
 * The options are returned as nested arrays, the same shape a hand-written
 * config file has. Flat dotted keys such as `email.transport.host` would only
 * be found when Kirby asks for exactly that key, and Kirby reads several
 * option groups as a whole instead: `option('email')`, `option('thumbs')` and
 * `option('cache.pages')` would all miss them.
 *
 * @see https://getkirby.com/docs/reference/system/options
 */

$options = [];

$read = static function (string $name): ?string {
	$value = getenv($name);

	return is_string($value) && $value !== '' ? $value : null;
};

$bool = static function (string $value): bool {
	return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
};

// Kirby takes the protocol by name, or `true` to derive it from the port,
// which only works for 587 and 465.
$security = static function (string $value, string $variable): string|bool {
	if (in_array(strtolower($value), ['tls', 'ssl'], true)) {
		return strtolower($value);
	}

	$switch = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

	if ($switch === null) {
		throw new InvalidArgumentException($variable . ' must be tls, ssl, true or false, got "' . $value . '"');
	}

	return $switch;
};

$set = static function (array &$array, string $path, mixed $value): void {
	$keys = explode('.', $path);
	$last = array_pop($keys);
	$node = &$array;

	foreach ($keys as $key) {
		if (is_array($node[$key] ?? null) === false) {
			$node[$key] = [];
		}

		$node = &$node[$key];
	}

	$node[$last] = $value;
};

/**
 * option path => [env var, cast]
 *
 * Casts: 'string', 'bool', 'int', 'list' (comma separated), 'security'.
 */
$map = [
	'url'                           => ['KIRBY_URL', 'string'],
	'debug'                         => ['KIRBY_DEBUG', 'bool'],
	'panel.install'                 => ['KIRBY_PANEL_INSTALL', 'bool'],
	'panel.slug'                    => ['KIRBY_PANEL_SLUG', 'string'],
	'panel'                         => ['KIRBY_PANEL', 'bool'],
	'languages'                     => ['KIRBY_LANGUAGES', 'bool'],
	'smartypants'                   => ['KIRBY_SMARTYPANTS', 'bool'],
	'date.handler'                  => ['KIRBY_DATE_HANDLER', 'string'],
	'content.locking'               => ['KIRBY_CONTENT_LOCKING', 'bool'],
	'cache.pages.active'            => ['KIRBY_CACHE_PAGES', 'bool'],
	'cache.pages.type'              => ['KIRBY_CACHE_PAGES_TYPE', 'string'],
	'thumbs.driver'                 => ['KIRBY_THUMBS_DRIVER', 'string'],
	'thumbs.quality'                => ['KIRBY_THUMBS_QUALITY', 'int'],
	'api.basicAuth'                 => ['KIRBY_API_BASIC_AUTH', 'bool'],
	'api.allowInsecure'             => ['KIRBY_API_ALLOW_INSECURE', 'bool'],
	'auth.methods'                  => ['KIRBY_AUTH_METHODS', 'list'],
	'auth.trials'                   => ['KIRBY_AUTH_TRIALS', 'int'],
	'auth.challenge.email.from'     => ['KIRBY_AUTH_EMAIL_FROM', 'string'],
	'auth.challenge.email.fromName' => ['KIRBY_AUTH_EMAIL_FROM_NAME', 'string'],
	'email.transport.type'          => ['KIRBY_EMAIL_TRANSPORT', 'string'],
	'email.transport.host'          => ['KIRBY_EMAIL_HOST', 'string'],
	'email.transport.port'          => ['KIRBY_EMAIL_PORT', 'int'],
	'email.transport.username'      => ['KIRBY_EMAIL_USER', 'string'],
	'email.transport.security'      => ['KIRBY_EMAIL_SECURITY', 'security'],
];

foreach ($map as $option => [$variable, $cast]) {
	if (($value = $read($variable)) === null) {
		continue;
	}

	$value = match ($cast) {
		'bool' => $bool($value),
		'int'  => (int)$value,
		'list'     => array_values(array_filter(array_map('trim', explode(',', $value)))),
		'security' => $security($value, $variable),
		default    => $value,
	};

	// `panel` is both a switch and the parent of `panel.*`. Kirby only checks
	// the switch for `false`, so switching it on is the default and must not
	// replace the nested options that are already set.
	if ($value === true && is_array($options[$option] ?? null)) {
		continue;
	}

	$set($options, $option, $value);
}

// The SMTP password is read separately so that it can also come from a mounted
// secret file instead of the process environment.
$password = $read('KIRBY_EMAIL_PASSWORD');

if ($password === null && ($file = $read('KIRBY_EMAIL_PASSWORD_FILE')) !== null && is_readable($file)) {
	$password = trim((string)file_get_contents($file));
}

if ($password !== null) {
	$set($options, 'email.transport.password', $password);
}

// Kirby only logs in to the SMTP server when `auth` is set, so credentials
// on their own would be silently ignored.
if (isset($options['email']['transport']['username']) || isset($options['email']['transport']['password'])) {
	$options['email']['transport']['auth'] = true;
}

// Kirby's defaults for content.salt and cookie.key are the same in every
// container of this image. Each comes from its variable, a mounted secret
// file, or the value the entrypoint generated in the storage root.
$roots   = require __DIR__ . '/roots.php';
$secrets = require __DIR__ . '/secrets.php';
$paths   = $roots(($read('KIRBY_APP_ROOT') ?? '/app') . '/public');
$storage = $paths['storage'];

foreach ($secrets($storage) as $option => [$variable, $generated]) {
	$secret = $read($variable);
	$file   = $read($variable . '_FILE') ?? $generated;

	if ($secret === null && is_readable($file)) {
		$secret = trim((string)file_get_contents($file));
	}

	if ($secret !== null && $secret !== '') {
		$set($options, $option, $secret);
	}
}

// PHP copies the server's environment into $_SERVER and $_ENV, and with
// `debug` on, Kirby's error page lists both to whoever triggers an error. The
// front controller removes the variables that carry the image's secrets from
// both before Kirby boots, whatever the config says. They are also on the
// page's blocklist, for entry points that do not go through it.
//
// The blocklist is keyed by variable name; Kirby only reads the values. A
// config that adds its own variable the way the README shows,
// `['whoops' => ['blocklist' => ['_SERVER' => ['MY_API_KEY' => 'MY_API_KEY']]]]`
// merged with array_replace_recursive(), therefore adds to these entries
// instead of overwriting them by index. `whoops: false` still switches the
// page off, and `whoops: true` switches it on without a blocklist.
$sensitive = require __DIR__ . '/sensitive-env.php';
$masked    = array_combine($sensitive, $sensitive);

$withMasks = static function (mixed $whoops) use ($masked): mixed {
	if (is_array($whoops) === false) {
		return $whoops;
	}

	foreach (['_SERVER', '_ENV'] as $superglobal) {
		$listed = $whoops['blocklist'][$superglobal] ?? [];
		$keyed  = [];

		// Entries given as a plain list are keyed by their name as well.
		foreach (is_array($listed) ? $listed : [$listed] as $key => $name) {
			$keyed[is_string($key) ? $key : (string)$name] = $name;
		}

		$whoops['blocklist'][$superglobal] = $keyed + $masked;
	}

	return $whoops;
};

$options['whoops'] = $withMasks(['blocklist' => []]);

// The Panel saves languages and their variables as PHP files in the site
// root. When that root is part of the container, they are lost with it, and
// the content Kirby renamed for them stays behind as *.<code>.txt files the
// site no longer reads. Changes that cannot last are refused before Kirby
// writes anything. The hook names contain dots, so they bypass $set, and the
// closure is not static because Kirby binds itself to every hook it runs.
$refuse = function () use ($paths): void {
	$persisted = require __DIR__ . '/persisted.php';

	if ($persisted($paths['site']) === false) {
		// Named, because Kirby 5 reads a positional string through its
		// deprecated $args parameter, and Kirby 6 has dropped that parameter.
		throw new Kirby\Exception\PermissionException(
			message: 'Languages are stored in ' . $paths['site'] . '/languages, which this container does not keep: ' .
			'the change would be lost when the container is replaced. Mount a volume at ' . $paths['site'] .
			', or add the language to site/languages in your own image.'
		);
	}
};

foreach (['create', 'update', 'delete'] as $action) {
	$options['hooks']['language.' . $action . ':before'] = $refuse;
}

if (($json = $read('KIRBY_OPTIONS_JSON')) !== null) {
	$decoded = json_decode($json, true);

	if (is_array($decoded) === false) {
		throw new InvalidArgumentException('KIRBY_OPTIONS_JSON is not a valid JSON object: ' . json_last_error_msg());
	}

	// Option groups are merged, so `{"email":{"presets":…}}` keeps the
	// transport built from the KIRBY_EMAIL_* variables. Lists such as
	// `routes` or `auth.methods` are replaced as a whole; merging them by
	// index would mix the two lists.
	$merge = static function (array $base, array $override) use (&$merge): array {
		foreach ($override as $key => $value) {
			$current = $base[$key] ?? null;

			$base[$key] = is_array($value) && is_array($current) && array_is_list($value) === false && array_is_list($current) === false
				? $merge($current, $value)
				: $value;
		}

		return $base;
	};

	$options = $merge($options, $decoded);

	// A blocklist given as a list, `{"_SERVER":["MY_API_KEY"]}`, replaced the
	// image's entries above; they are added back.
	$options['whoops'] = $withMasks($options['whoops'] ?? null);

	if ($options['whoops'] === null) {
		unset($options['whoops']);
	}
}

return $options;
