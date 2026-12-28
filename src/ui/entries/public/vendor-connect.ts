/**
 * "Fill in with my PagBank login" button of the Dokan and WCFM vendor payment settings.
 *
 * Opens PagBank's authorization in a popup; the callback saves the account id and posts it
 * back, so the field shows what was saved and a later form save keeps it.
 */

interface VendorConnectConfig {
	url: string;
	messageType: string;
	i18n: {
		connecting: string;
		connected: string;
		error: string;
		popupBlocked: string;
	};
}

interface VendorConnectMessage {
	type?: string;
	success?: boolean;
	account_id?: string;
	error?: string;
}

declare global {
	interface Window {
		PagBankVendorConnectConfig?: VendorConnectConfig;
	}
}

const config = window.PagBankVendorConnectConfig;

const openPopup = (): Window | null => {
	const width = 600;
	const height = 700;
	const left = window.screenX + (window.outerWidth - width) / 2;
	const top = window.screenY + (window.outerHeight - height) / 2;

	return window.open(
		"about:blank",
		"pagbank_vendor_connect",
		`width=${width},height=${height},left=${left},top=${top},scrollbars=yes,resizable=yes`,
	);
};

const connect = async (button: HTMLButtonElement, settings: VendorConnectConfig): Promise<void> => {
	const status = button.parentElement?.querySelector<HTMLElement>(
		".pagbank-vendor-connect-status",
	);
	const field = document.getElementById(button.dataset.target ?? "") as HTMLInputElement | null;
	const setStatus = (text: string): void => {
		if (status) {
			status.textContent = text;
		}
	};

	// Opened before the request, while the click still allows pop-ups.
	const popup = openPopup();

	if (!popup) {
		setStatus(settings.i18n.popupBlocked);
		return;
	}

	button.disabled = true;
	setStatus(settings.i18n.connecting);

	let finished = false;

	const finish = (text: string): void => {
		finished = true;
		button.disabled = false;
		setStatus(text);
		window.removeEventListener("message", onMessage);
	};

	const onMessage = (event: MessageEvent): void => {
		const data = event.data as VendorConnectMessage;

		if (event.source !== popup || data?.type !== settings.messageType) {
			return;
		}

		if (data.success && data.account_id) {
			if (field) {
				field.value = data.account_id;
				field.dispatchEvent(new Event("change", { bubbles: true }));
			}

			finish(settings.i18n.connected);
			return;
		}

		finish(data.error ?? settings.i18n.error);
	};

	window.addEventListener("message", onMessage);

	try {
		const response = await fetch(settings.url, { credentials: "same-origin" });
		const body = (await response.json()) as { success?: boolean; data?: { url?: string } };

		if (!body.success || !body.data?.url) {
			throw new Error("No authorization URL");
		}

		popup.location.href = body.data.url;
	} catch {
		popup.close();
		finish(settings.i18n.error);
		return;
	}

	// Closing the popup without finishing gives the button back.
	const watch = window.setInterval(() => {
		if (finished) {
			window.clearInterval(watch);
		} else if (popup.closed) {
			window.clearInterval(watch);
			finish("");
		}
	}, 500);
};

if (config) {
	document.addEventListener("click", (event) => {
		const button = (event.target as Element | null)?.closest<HTMLButtonElement>(
			"button.pagbank-vendor-connect",
		);

		if (button && !button.disabled) {
			event.preventDefault();
			void connect(button, config);
		}
	});
}

export {};
