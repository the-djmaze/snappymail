/* SnappyMail Webmail (c) SnappyMail Team | Licensed under MIT */

export const config = {
	head: {
		agpl: '/* SnappyMail Webmail (c) SnappyMail | Licensed under AGPL v3 */'
	},
	devVersion: '0.0.0',

	destPath: '',
	cleanPath: '',

	paths: {}
};

config.versionPath = 'snappymail/v/' + config.devVersion;

config.paths.globjs = 'dev/**/*.js';
config.paths.staticJS = config.versionPath + '/static/js/';
config.paths.staticMinJS = config.versionPath + '/static/js/min/';
config.paths.staticCSS = config.versionPath + '/static/css/';

config.paths.less = {
	paths: [
		import.meta.dirname + '/dev/Styles',
		import.meta.dirname + 'vendors/bootstrap/less'
	]
};

config.paths.css = {
	main: {
		name: 'app.css',
		src: [
			'vendors/normalize.css/normalize.css',
			'vendors/fontastic/styles.css',
			'dev/Styles/@Main.less'
		]
	},
	admin: {
		name: 'admin.css',
		src: [
			'vendors/fontastic/styles.css',
			'dev/Styles/@Admin.less'
		]
	},
	boot: {
		name: 'boot.css',
		src: [
			'dev/Styles/@Boot.css'
		]
	}
};

config.paths.js = {
	libs: {
		name: 'libs.js',
		src: [
			'dev/prototype.js',
			'dev/dragdropgecko.js',
			'dev/shortcuts.js',
			'vendors/routes/hasher.js',
			'vendors/routes/crossroads.js',
			'vendors/jua/jua.js',
			'vendors/bootstrap/js/bootstrap.native.js',
			'vendors/knockout/build/output/knockout-latest.js',
//			'vendors/knockout/build/output/knockout-latest.debug.js',
			'vendors/squire2/dist/squire-raw.js',
			'vendors/mathiasbynens/punycode.js',
			'vendors/turndown/dist/turndown.snappymail.js',
			'dev/External/SquireUI.js'
		]
	},
	sieve: {
		name: 'sieve.js'
	},
	app: {
		name: 'app.js'
	},
	admin: {
		name: 'admin.js'
	}
};
