import { AbstractModel } from 'Sieve/Model/Abstract';

export class SieveScriptModel extends AbstractModel
{
	constructor() {
		super();

		this.addObservables({
			name: '',
			active: false,
			body: '',

			exists: false,
			nameError: false,
			askDelete: false,
			hasChanges: false
		});

//		this.saving = ko.observable(false).extend({ debounce: 200 });

		this.addSubscribables({
			name: () => this.hasChanges(true),
			body: () => this.hasChanges(true)
		});
	}

	verify() {
		this.nameError(!this.name());
		return !this.nameError();
	}

	toJSON() {
		return {
			name: this.name,
			active: this.active,
			body: this.body
		};
	}

	/**
	 * @static
	 * @param {FetchJsonScript} json
	 * @returns {?SieveScriptModel}
	 */
	static reviveFromJson(json, ignoreValidation) {
		const script = super.reviveFromJson(json, ignoreValidation);
		if (script) {
			script.exists(true);
			script.hasChanges(false);
		}
		return script;
	}
}

export class RainLoopScriptModel extends SieveScriptModel
{
	/**
	 * Only 'rainloop.user' script supports filters
	 */
	get allowFilters() {
		return true;
	}
}
