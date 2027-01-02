/**
 * What the card forms of every checkout share: reaching PagBank's SDK, 3DS and the message of a failure.
 *
 * @package PagBank_WooCommerce
 */

/** Without an answer for this long, a request is given up. The SDK gives its 3DS library 15 seconds to load. */
const REQUEST_TIMEOUT_MS = 30 * 1000;

// The customer may need minutes at the bank, but the 3DS session is dead by then.
const CHALLENGE_TIMEOUT_MS = 30 * 60 * 1000;

const SDK_REQUEST = /\/checkout-sdk\//;

interface CardPaymentMessages {
	card_unavailable: string;
	threeds_unavailable: string;
	threeds_auth_error: string;
}

/** An error whose message was written for the customer. */
export class CustomerError extends Error {}

export const getCustomerMessage = (error: unknown, fallback: string): string => {
	if (error instanceof CustomerError) {
		return error.message;
	}

	console.error(error);

	return fallback;
};

/** PagBank's SDK, which an ad blocker or the network may have kept from loading. */
export const getPagBankSdk = (messages: CardPaymentMessages): typeof PagSeguro => {
	if (typeof PagSeguro === "undefined") {
		throw new CustomerError(messages.card_unavailable);
	}

	return PagSeguro;
};

class TimeoutError extends Error {}

/** Gives up, aborting the signal, unless the task ends or extends the deadline before it. */
const withDeadline = async <T>(
	task: (signal: AbortSignal, extend: (timeout: number) => void) => Promise<T>,
): Promise<T> => {
	const controller = new AbortController();
	let timer: ReturnType<typeof setTimeout> | undefined;
	let expire = (): void => {};

	const expired = new Promise<never>((_, reject) => {
		expire = () => {
			reject(new TimeoutError("PagBank 3DS timed out"));
			controller.abort();
		};
	});

	const extend = (timeout: number): void => {
		clearTimeout(timer);
		timer = setTimeout(expire, timeout);
	};

	extend(REQUEST_TIMEOUT_MS);

	try {
		return await Promise.race([task(controller.signal, extend), expired]);
	} finally {
		clearTimeout(timer);
	}
};

/** Asks the store for a 3DS session, with the HTTP client of each checkout. */
export const requestThreeDSSession = async <T>(
	request: (signal: AbortSignal) => Promise<{ success: boolean; data: T }>,
	messages: CardPaymentMessages,
): Promise<T> => {
	try {
		const { success, data } = await withDeadline(request);

		if (!success || !data) {
			throw new Error("PagBank 3DS session refused");
		}

		return data;
	} catch (error) {
		console.error(error);
		throw new CustomerError(messages.threeds_unavailable);
	}
};

/**
 * Tells when the SDK makes a request, and lets the signal abort it: the SDK takes neither a timeout
 * nor a signal, and does not say when the challenge of the bank is over.
 *
 * Returns the function that stops it.
 */
const watchSdkRequests = (signal: AbortSignal, onRequest: () => void): (() => void) => {
	const originalFetch = window.fetch;
	let isWatching = true;

	const watchedFetch: typeof fetch = (input, init) => {
		// One with a signal belongs to a newer attempt, whose watcher wraps this one.
		if (!isWatching || init?.signal || !SDK_REQUEST.test(String(input))) {
			return originalFetch.call(window, input, init);
		}

		if (!signal.aborted) {
			onRequest();
		}

		return originalFetch.call(window, input, { ...init, signal });
	};

	window.fetch = watchedFetch;

	return () => {
		isWatching = false;

		if (window.fetch === watchedFetch) {
			window.fetch = originalFetch;
		}
	};
};

/**
 * Authenticates a payment with 3DS. Nothing that arrives after it gives up reaches the caller.
 */
export const authenticateThreeDS = async (
	session: Required<PagSeguroSetUpParameters>,
	data: PagSeguro3DSAuthenticationRequest["data"],
	messages: CardPaymentMessages,
): Promise<PagSeguro3DSAuthenticationResponse> => {
	const sdk = getPagBankSdk(messages);

	try {
		return await withDeadline(async (signal, extend) => {
			const stopWatching = watchSdkRequests(signal, () => extend(REQUEST_TIMEOUT_MS));

			try {
				sdk.setUp(session);

				// Its onFailure and onError never run: a failure only rejects the promise.
				return await sdk.authenticate3DS({
					data,
					beforeChallenge: (challenge) => {
						if (signal.aborted) {
							return;
						}

						extend(CHALLENGE_TIMEOUT_MS);
						challenge.open();
					},
				});
			} finally {
				stopWatching();
			}
		});
	} catch (error) {
		console.error(
			"PagBank 3DS authentication error:",
			error instanceof sdk.PagSeguroError ? error.detail : error,
		);

		throw new CustomerError(
			error instanceof TimeoutError
				? messages.threeds_unavailable
				: messages.threeds_auth_error,
		);
	}
};
