/* RainLoop Webmail (c) RainLoop Team | MIT */
(doc => {
	const
		defined = v => undefined !== v,
		/**
		 * @param {*} aItems
		 * @param {Function} fFileCallback
		 * @param {number=} iLimit = 20
		 */
		getDataFromFiles = (aItems, fFileCallback, iLimit) =>
		{
			if (aItems?.length) {
				let
					oFile,
					iCount = 0,
					bCallLimit = false
				;

				[...aItems].forEach(oItem => {
					if (oItem) {
						if (iLimit && iLimit < ++iCount) {
							if (!bCallLimit) {
								bCallLimit = true;
//								fLimitCallback(iLimit);
							}
						} else {
							oFile = getDataFromFile(oItem);
							oFile && fFileCallback(oFile);
						}
					}
				});
			}
		},

		addEventListeners = (element, obj) =>
			Object.entries(obj).forEach(([key, value]) => element.addEventListener(key, value)),

		/**
		 * @param {*} oFile
		 * @return {Object}
		 */
		getDataFromFile = oFile =>
		{
			return oFile.size
				? {
					fileName: (oFile.name || '').replace(/^.*\/([^/]*)$/, '$1'),
					size: oFile.size,
					file: oFile
				}
				: null; // Folder
		},

		eventContainsFiles = oEvent => oEvent.dataTransfer.types.includes('Files');

	class Queue extends Array
	{
		#running;
		push(fn, ...args) {
			super.push([fn, args]);
			this.call();
		}
		call() {
			if (!this.#running) {
				this.#running = true;
				let f;
				while ((f = this.shift())) f[0](...f[1]);
				this.#running = false;
			}
		}
	}

	/**
	 * @constructor
	 * @param {Object=} options
	 */
	class Jua
	{
		#oEvents = {
			onSelect: null,
			onStart: null,
			onComplete: null,
			onProgress: null,
			onDragEnter: null,
			onDragLeave: null,
			onBodyDragEnter: null,
			onBodyDragLeave: null
		};

		constructor(options)
		{
			let timer,
				el = options.clickElement;

			const self = this,

				oXhrs = {},

				oUids = {},

				oQueue = new Queue(),

				timerStart = fn => {
					timerStop();
					timer = setTimeout(fn, 200);
				},

				timerStop = () => {
					timer && clearTimeout(timer);
					timer = 0;
				},

				runEvent = (sName, ...aArgs) =>
					self.#oEvents[sName]?.apply(null, aArgs),

				addFile = oFileInfo => {
					const sUid = 'jua-uid-' + Jua.randomId(16) + '-' + (Date.now().toString()),
						fOnSelect = self.#oEvents['onSelect'];
					if (oFileInfo && (!fOnSelect || (false !== fOnSelect(sUid, oFileInfo)))) {
						oUids[sUid] = true;
						oQueue.push((...args) => uploadTask(...args), sUid, oFileInfo);
					} else {
						self.cancel(sUid);
					}
				},

				uploadTask = (sUid, oFileInfo) => {
					if (false === oUids[sUid] || !oFileInfo || !oFileInfo.file) {
						return false;
					}

					try
					{
						const
							oXhr = new XMLHttpRequest(),
							oFormData = new FormData(),
							sAction = options.action,
							fProgressFunction = self.#oEvents['onProgress']
						;

						oXhr.open('POST', sAction, true);
						// The server refuses uploads without the CSRF token
						const sToken = rl.settings.app('token');
						sToken && oXhr.setRequestHeader('X-SM-Token', sToken);

						if (fProgressFunction && oXhr.upload) {
							oXhr.upload.onprogress = oEvent => {
								if (oEvent && oEvent.lengthComputable && defined(oEvent.loaded) && defined(oEvent.total)) {
									fProgressFunction(sUid, oEvent.loaded, oEvent.total);
								}
							};
						}

						oXhr.onreadystatechange = () => {
							if (4 === oXhr.readyState) {
								delete oXhrs[sUid];
								let bResult = false,
									oResult = null;
								if (200 === oXhr.status) {
									try
									{
										oResult = JSON.parse(oXhr.responseText);
										bResult = true;
									}
									catch (e)
									{
										console.error(e);
									}
								}
								runEvent('onComplete', sUid, bResult, oResult);
							}
						};

						runEvent('onStart', sUid);

						oFormData.append(options.name, oFileInfo.file);

						oXhr.send(oFormData);

						oXhrs[sUid] = oXhr;
						return true;
					}
					catch (oError)
					{
						console.error(oError)
					}

					return false;
				},

				createInput = oClickElement => {
					if (oClickElement) {
						const
							limit = options.limit,
							oInput = doc.createElement('input'),
							onClick = ()=>oInput.click();

						oInput.type = 'file';
						oInput.tabIndex = -1;
						oInput.style.display = 'none';
						oInput.multiple = 1 != limit;

						oClickElement.addEventListener('click', onClick);

						oInput.addEventListener('input', () => {
							const fFileCallback = oFile => {
								addFile(oFile);
								setTimeout(() => {
									oInput.remove();
									oClickElement.removeEventListener('click', onClick);
									createInput(oClickElement);
								}, 10);
							};
							if (oInput.files?.length) {
								getDataFromFiles(oInput.files, fFileCallback, limit);
							} else {
								fFileCallback({
									fileName: oInput.value.split(/\\\//).pop(),
									size: null,
									file : null
								});
							}
						});
					}
				};

			self.cancel = sUid => {
				oUids[sUid] = false;
				if (oXhrs[sUid]) {
					try
					{
						oXhrs[sUid].abort && oXhrs[sUid].abort();
					}
					catch (oError)
					{
						console.error(oError);
					}

					delete oXhrs[sUid];
				}
			};

			options = Object.assign({
				action: '',
				name: 'uploader',
				limit: 0,
//				clickElement:
//				dragAndDropElement:
			}, options || {});

			// clickElement
			if (el) {
				el.style.position = 'relative';
				el.style.overflow = 'hidden';
				if ('inline' === el.style.display) {
					el.style.display = 'inline-block';
				}

				createInput(el);
			}

			el = options.dragAndDropElement;
			if (el) {
				addEventListeners(doc, {
					dragover: oEvent => {
						if (eventContainsFiles(oEvent)) {
							timerStop();
							if (el.contains(oEvent.target)) {
								oEvent.dataTransfer.dropEffect = 'copy';
								oEvent.stopPropagation();
							} else {
								oEvent.dataTransfer.dropEffect = 'none';
							}
							oEvent.preventDefault();
						}
					},
					dragenter: oEvent => {
						if (eventContainsFiles(oEvent)) {
							timerStop();
							oEvent.preventDefault();
							runEvent('onBodyDragEnter', oEvent);
							if (el.contains(oEvent.target)) {
								timerStop();
								runEvent('onDragEnter', el, oEvent);
							}
						}
					},
					dragleave: oEvent => {
						if (eventContainsFiles(oEvent)) {
							let oRelatedTarget = doc.elementFromPoint(oEvent.clientX, oEvent.clientY);
							if (!oRelatedTarget || !el.contains(oRelatedTarget)) {
								runEvent('onDragLeave', el, oEvent);
							}
							timerStart(() => runEvent('onBodyDragLeave', oEvent))
						}
					},
					drop: oEvent => {
						if (eventContainsFiles(oEvent)) {
							timerStop();
							oEvent.preventDefault();
							if (el.contains(oEvent.target)) {
								getDataFromFiles(
									oEvent.files || oEvent.dataTransfer.files,
									oFile => {
										if (oFile) {
											addFile(oFile);
										}
									},
									options.limit
								);
							}
						}
						runEvent('onDragLeave', oEvent);
						runEvent('onBodyDragLeave', oEvent);
					}
				});
			}
		}

		/**
		 * @param {string} sName
		 * @param {Function} fFunc
		 */
		on(sName, fFunc)
		{
			this.#oEvents[sName] = fFunc;
			return this;
		}
	}

	Jua.randomId = len => {
		let arr = new Uint8Array((len || 32) / 2);
		crypto.getRandomValues(arr);
		return arr.map(dec => dec.toString(16).padStart(2,'0')).join('');
	}

	this.Jua = Jua;

})(document);
