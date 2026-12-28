/**
 * "Fill in with my PagBank login" button of the Dokan and WCFM vendor payment settings.
 *
 * Opens PagBank's authorization in a popup. PagBank's login page cuts the popup off from this
 * window, so the callback keeps the result on the server and this page polls for it, then shows
 * the saved account id so a later form save keeps it.
 */

interface VendorConnectConfig {
	url: string;
	statusUrl: string;
	i18n: {
		connecting: string;
		connected: string;
		error: string;
		popupBlocked: string;
	};
}

interface VendorConnectStatus {
	pending?: boolean;
	success?: boolean;
	account_id?: string;
	error?: string;
}

declare global {
	interface Window {
		PagBankVendorConnectConfig?: VendorConnectConfig;
	}
}

const POLL_INTERVAL = 2000;
// The pending authorization expires on the server after 15 minutes.
const POLL_LIMIT = 15 * 60 * 1000;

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

const getJson = async <T>(url: string): Promise<{ success?: boolean; data?: T }> => {
	const response = await fetch(url, { credentials: "same-origin" });

	return response.json();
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

	const finish = (text: string): void => {
		button.disabled = false;
		setStatus(text);
	};

	try {
		const body = await getJson<{ url?: string }>(settings.url);

		if (!body.success || !body.data?.url) {
			throw new Error("No authorization URL");
		}

		popup.location.href = body.data.url;
	} catch {
		popup.close();
		finish(settings.i18n.error);
		return;
	}

	const startedAt = Date.now();

	while (Date.now() - startedAt < POLL_LIMIT) {
		await new Promise((resolve) => window.setTimeout(resolve, POLL_INTERVAL));

		let result: VendorConnectStatus | undefined;

		try {
			result = (await getJson<VendorConnectStatus>(settings.statusUrl)).data;
		} catch {
			continue;
		}

		if (!result || result.pending) {
			continue;
		}

		if (result.success && result.account_id) {
			if (field) {
				field.value = result.account_id;
				field.dispatchEvent(new Event("change", { bubbles: true }));
			}

			finish(settings.i18n.connected);
		} else {
			finish(result.error ?? settings.i18n.error);
		}

		return;
	}

	finish("");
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
