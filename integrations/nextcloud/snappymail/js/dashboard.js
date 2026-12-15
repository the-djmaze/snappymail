(()=>{
	let dashboard;
	const
		selector = 'a[target="_blank"][href*=snappymail]',

		removeTarget = () => {
			dashboard.querySelectorAll(selector).forEach(node => {
				console.log({ḿodify:node});
				node.removeAttribute('target');
			});
		},

		init = () => {
			try {
				dashboard = document.getElementById('app-dashboard');
				if (dashboard) {

					removeTarget();

					const observer = new MutationObserver(mutationList => {
						let modify = false;
						for (const mutation of mutationList) {
							if (mutation.type === 'childList') {
								for (const node of mutation.addedNodes) {
									if (/*node.nodeType === Node.ELEMENT_NODE &&*/node.querySelector && node.querySelector(selector)) {
										modify = true;
										break;
									}
								}
							}
							if (modify) break;
						}
						if (modify) {
							clearTimeout(observer.timer);
							observer.timer = setTimeout(()=>removeTarget(), 100);
						}
					});

					observer.observe(dashboard, { attributes: false, childList: true, subtree: true });
				}

			} catch (error) {
				console.error('SnappyMail: Error during initialization:', error);
			}
		};

	// Start when DOM is ready
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
