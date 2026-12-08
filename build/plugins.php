<?php
define('PLUGINS_DEST_DIR', __DIR__ . '/dist/releases/plugins');

if (isset($options['sign'])) {
	$pkey_file = $_SERVER['HOME'].'/.snappymail/sign_releases.pem';
	if (is_file($pkey_file)) {
		$private_key = openssl_pkey_get_private('file://'.$pkey_file);
/*
	} else {
		$private_key = openssl_pkey_new(array(
			'digest_alg' => 'sha512',
			'private_key_bits' => 4096,
			'private_key_type' => OPENSSL_KEYTYPE_RSA,
		));
		openssl_pkey_export($private_key, $private_key_pem);
		file_put_contents($pkey_file, $private_key_pem);
		$public_key_pem = openssl_pkey_get_details($private_key)['key'];
		file_put_contents(str_replace('.pem', '.pub', $pkey_file), $public_key_pem);
*/
	}
	if (!$private_key) {
		exit("\n{$pkey_file} failed\n");
	}
}

is_dir(PLUGINS_DEST_DIR) || mkdir(PLUGINS_DEST_DIR, 0777, true);
$files = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator(PLUGINS_DEST_DIR, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($files as $fileinfo) {
    $fileinfo->isDir() || unlink($fileinfo->getRealPath());
}

$terser = ROOT_DIR . '/node_modules/terser/bin/terser';

$manifest = [];
require ROOT_DIR . '/snappymail/v/0.0.0/app/libraries/RainLoop/Plugins/AbstractPlugin.php';
$keys = [
	'author',
	'category',
	'description',
	'file',
	'id',
	'license',
	'name',
	'release',
	'required',
	'type',
	'url',
	'version'
];

$released = [
	'add-x-originating-ip-header',
	'attachments-force-open',
	'avatars',
	'backup',
	'black-list',
	'cache-apcu',
	'cache-memcache',
	'cache-redis',
	'change-password',
	'change-password-froxlor',
	'change-password-hestia',
	'change-password-hmailserver',
	'change-password-ispconfig',
	'change-password-mailcow',
	'change-password-poppassd',
	'compact-composer',
	'conversation',
	'custom-login-mapping',
	'haveibeenpwned',
	'ics-viewer',
	'imap-contacts-suggestions',
	'kolab',
	'ldap-contacts-suggestions',
	'ldap-identities',
	'ldap-login-mapping',
	'ldap-mail-accounts',
	'login-autoconfig',
	'login-cpanel',
	'login-external',
	'login-external-sso',
	'login-gmail',
	'login-http',
	'login-o365',
	'login-oidc',
	'login-override',
	'login-register',
	'login-remote',
	'login-virtuser',
	'mailbox-detect',
	'nextcloud',
	'override-smtp-credentials',
	'proxy-auth',
	'proxy-mapping',
	'search-filters',
	'security-mxss',
	'send-later',
	'send-save-in',
	'set-remote-addr',
	'smtp-use-from-adr-account',
	'snowfall-on-login-screen',
	'two-factor-auth',
	'view-ics',
	'white-list'
];

foreach (glob(ROOT_DIR . '/plugins/*', GLOB_NOSORT | GLOB_ONLYDIR) as $dir) {
	if (is_file("{$dir}/index.php") && !strpos($dir, '.bak')) {
		$name = basename($dir);
		if (isset($options['plugin'])) {
			if ($options['plugin'] != $name) {
				continue;
			}
		} else if (!isset($options['plugins-all']) && !in_array($name, $released)) {
			echo "s {$name}\n";
			continue;
		}
		require "{$dir}/index.php";
		$class = new ReflectionClass(str_replace('-', '', $name) . 'Plugin');
		$manifest_item = [];
		foreach ($class->getConstants() as $key => $value) {
			$key = \strtolower($key);
			if (in_array($key, $keys)) {
				$manifest_item[$key] = $value;
			}
		}
		$version = $manifest_item['version'];
		if (0 < floatval($version)) {
			echo "+ {$name} {$version}\n";

			// Minify JavaScript
			foreach (glob("{$dir}/*.js") as $file) {
				if (!strpos($file,'.min')) {
					$mfile = str_replace('.js', '.min.js', $file);
					passthru("{$terser} {$file} --output {$mfile} --compress 'drop_console' --ecma 6 --mangle");
				}
			}
			foreach (glob("{$dir}/js/*.js") as $file) {
				if (!strpos($file,'.min')) {
					$mfile = str_replace('.js', '.min.js', $file);
					passthru("{$terser} {$file} --output {$mfile} --compress 'drop_console' --ecma 6 --mangle");
				}
			}

			$manifest_item['type'] = 'plugin';
			$manifest_item['id']   = $name;
			$manifest_item['file'] = "plugins/{$name}-{$version}.tgz";
			$tar_destination = PLUGINS_DEST_DIR . "/{$name}-{$version}.tar";
			$tgz_destination = PLUGINS_DEST_DIR . "/{$name}-{$version}.tgz";
			@unlink($tgz_destination);
			@unlink("{$tar_destination}.gz");
			if (isset($options['phar'])) {
				$tar = new PharData($tar_destination);
			} else {
				$tar = new \SnappyMail\TAR($tgz_destination);
			}
			$tar->buildFromDirectory('./plugins/', '/' . \preg_quote("./plugins/{$name}/", '/') . '((?!\.bak).)*$/');
			if ($tar instanceof PharData) {
/*
				$private = \openssl_get_privatekey(\file_get_contents('private.pem'));
				$pkey = '';
				\openssl_pkey_export($private, $pkey);
				$tar->setSignatureAlgorithm(Phar::OPENSSL, $pkey);
				$tar->setSignatureAlgorithm(Phar::Phar::PGP, file_get_contents($private_key));
				$signature = $tar->getSignature();
*/
				$tar->compress(Phar::GZ);
				unlink($tar_destination);
				rename("{$tar_destination}.gz", $tgz_destination);
			} else {
				$tar->close();
			}
/*
			if (Phar::canWrite()) {
				$phar_destination = PLUGINS_DEST_DIR . "/{$name}.phar";
				@unlink($phar_destination);
				$tar = new Phar($phar_destination);
				$tar->buildFromDirectory("./plugins/{$name}/", '/^((?!\.bak).)*$/');
				$tar->compress(Phar::GZ);
				unlink($phar_destination);
				rename("{$phar_destination}.gz", $phar_destination);
			}
*/
			if (isset($options['sign'])) {
				$arg = escapeshellarg($tgz_destination);
				passthru('gpg --local-user ' . SIGNING_KEY . ' --armor --detach-sign ' . $arg, $return_var);
				$manifest_item['pgp_sig'] = trim(preg_replace('/-----(BEGIN|END) PGP SIGNATURE-----/', '', file_get_contents($tgz_destination.'.asc')));

				$signature = '';
				if (true !== openssl_sign(file_get_contents($tgz_destination), $signature, $private_key, \OPENSSL_ALGO_SHA256, 0)) {
					exit;
				}
				file_put_contents($tgz_destination . '.sig', $signature);
				$manifest_item['ssl_sig'] = base64_encode($signature);
			}
			ksort($manifest_item);
			$manifest[$name] = $manifest_item;

			foreach (glob("{$dir}/*.min.js") as $file) {
				unlink($file);
			}
			foreach (glob("{$dir}/js/*.min.js") as $file) {
				unlink($file);
			}
		} else {
			echo "- {$name} {$version}\n";
		}
	} else {
		echo "x {$name}\n";
	}
}

if (!isset($options['plugin'])) {
	ksort($manifest);
	$manifest = json_encode(array_values($manifest));
	$manifest = str_replace('{"', "\n\t{\n\t\t\"", $manifest);
	$manifest = str_replace('"}', "\"\n\t}", $manifest);
	$manifest = str_replace('}]', "}\n]", $manifest);
	$manifest = str_replace('","', "\",\n\t\t\"", $manifest);
	$manifest = str_replace('\/', '/', $manifest);
	if (isset($options['plugins-all'])) {
		file_put_contents(dirname(PLUGINS_DEST_DIR) . "/packages-all.json", $manifest);
	} else {
		file_put_contents(dirname(PLUGINS_DEST_DIR) . "/packages.json", $manifest);
	}
}

exit;
