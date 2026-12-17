import {
	capa,
	forEachObjectValue,
	getNotification,
	loading,
	Remote,
	scripts,
	serverError,
	serverErrorDesc,
	setError
} from 'Sieve/Utils';

import { SieveScriptModel, RainLoopScriptModel } from 'Sieve/Model/Script';
import { SieveScriptPopupView } from 'Sieve/View/Script';
import { RainLoopScriptPopupView } from 'Sieve/View/RainLoop';

// SieveUserStore
window.Sieve = {
	capa: capa,
	scripts: scripts,
	loading: loading,
	serverError: serverError,
	serverErrorDesc: serverErrorDesc,

	folderList: null,

	updateList: () => {
		if (!loading()) {
			loading(true);
			serverError(false);

			Remote.fetch('Filters', (iError, data) => {
				loading(false);
				scripts([]);

				if (iError) {
					capa([]);
					setError(getNotification(iError));
				} else {
					capa(data.Result.Capa);
/*
					scripts(
						data.Result.Scripts.map(aItem => SieveScriptModel.reviveFromJson(aItem)).filter(v => v)
					);
*/
					forEachObjectValue(data.Result.Scripts, value => {
						if ('rainloop.user' === value.name) {
							value = RainLoopScriptModel.reviveFromJson(value, 1);
							value && scripts.unshift(value);
						} else {
							value = SieveScriptModel.reviveFromJson(value);
							value && scripts.push(value);
						}
					});
				}
			});
		}
	},

	deleteScript: script => {
		serverError(false);
		Remote.request('FiltersScriptDelete',
			(iError, data) =>
				iError
					? setError(data?.messageAdditional || getNotification(iError))
					: scripts.remove(script)
			,
			{name:script.name()}
		);
	},

	editScript: script => {
		if (script instanceof RainLoopScriptModel) {
			RainLoopScriptPopupView.showModal([script]);
		} else {1
			SieveScriptPopupView.showModal(script ? [script] : null);
		}
	},

	setActiveScript(name) {
		serverError(false);
		Remote.request('FiltersScriptActivate',
			(iError, data) =>
				iError
					? setError(data?.messageAdditional || iError)
					: scripts.forEach(script => script.active(script.name() === name))
			,
			{name:name}
		);
	}
};
