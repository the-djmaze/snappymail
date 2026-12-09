(rl => { if (rl) {

	class SmtpPerIdentitySettings
	{
		constructor()
		{
			this.loading = ko.observable(false);
			this.saving = ko.observable(false);
			this.saved = ko.observable(false);
			this.rules = ko.observableArray([]);

			this.savingOrLoading = ko.computed(() => this.loading() || this.saving());
		}

		onBuild()
		{
			this.loading(true);
			this.saved(false);

			rl.pluginRemoteRequest((iError, oData) => {
				this.loading(false);
				if (!iError && oData && oData.Result) {
					this.rules(oData.Result.map(rule => ({
						email: rule.email,
						name: rule.name,
						host: ko.observable(rule.host || ''),
						port: ko.observable(rule.port || 465),
						secure: ko.observable(rule.secure || 'ssl'),
						user: ko.observable(rule.user || ''),
						pass: ko.observable(''),
						hasPass: ko.observable(!!rule.hasPass)
					})));
				}
			}, 'JsonLoadRules');
		}

		save()
		{
			if (this.saving()) {
				return;
			}
			this.saving(true);
			this.saved(false);

			rl.pluginRemoteRequest((iError, oData) => {
				this.saving(false);
				if (!iError && oData && oData.Result) {
					this.saved(true);
					this.rules().forEach(rule => {
						if (rule.host()) {
							rule.hasPass(rule.hasPass() || !!rule.pass());
						}
						rule.pass('');
					});
				}
			}, 'JsonSaveRules', {
				rules: JSON.stringify(this.rules().map(rule => ({
					email: rule.email,
					host: rule.host().trim(),
					port: parseInt(rule.port(), 10) || 465,
					secure: rule.secure(),
					user: rule.user().trim(),
					pass: rule.pass()
				})))
			});
		}
	}

	rl.addSettingsViewModel(SmtpPerIdentitySettings, 'SmtpPerIdentitySettings',
		'SMTP_PER_IDENTITY/TAB_NAME', 'SmtpPerIdentity');

}})(window.rl);
