(rl => { if (rl) {

	class ScheduledSendAdminSettings
	{
		constructor()
		{
			this.loading = ko.observable(false);
			this.configured = ko.observable(false);
			this.pending = ko.observable(0);
			this.failed = ko.observable(0);
			this.confirm = ko.observable(false);
			this.secret = ko.observable('');
			this.url = location.origin + location.pathname + '?ScheduledSendCron';
			this.cronLine = ko.computed(() =>
				'* * * * * curl -fsS -m 300 -H "X-Scheduled-Send-Secret: ' + this.secret() + '" "' + this.url + '" >/dev/null'
			);
		}

		onShow()
		{
			this.secret('');
			this.confirm(false);
			this.loading(true);
			rl.pluginRemoteRequest((iError, data) => {
				this.loading(false);
				if (!iError && data.Result) {
					this.configured(!!data.Result.configured);
					this.pending(data.Result.pending || 0);
					this.failed(data.Result.failed || 0);
				}
			}, 'ScheduledSendAdminStatus');
		}

		generate()
		{
			// A new secret makes the waiting messages unsendable: ask first
			if (this.configured() && !this.confirm()) {
				this.confirm(true);
			} else if (!this.loading()) {
				this.loading(true);
				rl.pluginRemoteRequest((iError, data) => {
					this.loading(false);
					this.confirm(false);
					if (!iError && data.Result?.secret) {
						this.configured(true);
						this.secret(data.Result.secret);
					}
				}, 'ScheduledSendAdminGenerate');
			}
		}
	}

	rl.addSettingsViewModelForAdmin(ScheduledSendAdminSettings, 'ScheduledSendAdminSettings',
		'SCHEDULED_SEND/TAB_ADMIN', 'scheduled-send');

}})(window.rl);
