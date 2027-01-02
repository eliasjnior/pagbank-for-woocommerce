/**
 * PagBank Connect component with OAuth flow.
 *
 * @package PagBank_WooCommerce
 */

import apiFetch from "@wordpress/api-fetch";
import { Button, Notice, Spinner } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import { useCallback, useState } from "react";
import { useConnectStatusQuery } from "../../hooks/useConnectStatusQuery";
import type { Environment } from "../../schemas/settings";
import { ConnectModal } from "./ConnectModal";
import { getScopePermissions } from "./scope-labels";

interface PagBankConnectProps {
	environment: Environment;
}

export const PagBankConnect = ({ environment }: PagBankConnectProps) => {
	const {
		connected,
		account_id,
		isLoading,
		isRefreshing,
		refresh,
		error,
		scopes,
		missing_scopes,
		expires_at,
		health,
	} = useConnectStatusQuery(environment);

	const hasMissingScopes = missing_scopes.length > 0;
	const [isModalOpen, setIsModalOpen] = useState(false);
	const [isConnecting, setIsConnecting] = useState(false);
	const [connectError, setConnectError] = useState<string | null>(null);

	const isLocalhost = window.pagbankSettings?.isLocalhost ?? false;
	const oauthNonce = window.pagbankSettings?.oauthNonce ?? "";
	const ajaxUrl = window.pagbankSettings?.ajaxUrl ?? "/wp-admin/admin-ajax.php";

	const handleOpenModal = useCallback(() => {
		if (isLocalhost) {
			setConnectError(
				__(
					"The PagBank connection is not available on localhost. Please use a valid domain.",
					"pagbank-for-woocommerce",
				),
			);
			return;
		}
		setConnectError(null);
		setIsModalOpen(true);
	}, [isLocalhost]);

	const handleCloseModal = useCallback(() => {
		setIsModalOpen(false);
	}, []);

	const handleConnect = useCallback(
		async (applicationId: string) => {
			setIsConnecting(true);
			setConnectError(null);

			try {
				const params = new URLSearchParams({
					action: "pagbank_woocommerce_oauth_url",
					nonce: oauthNonce,
					id: applicationId,
					environment,
				});

				const data = await apiFetch<{ oauth_url?: string }>({
					url: `${ajaxUrl}?${params.toString()}`,
					credentials: "same-origin",
				});

				if (!data.oauth_url) {
					throw new Error(__("Invalid authorization URL.", "pagbank-for-woocommerce"));
				}

				console.info("OAuth URL", data.oauth_url);

				// Open OAuth popup centered on screen
				const popupWidth = 600;
				const popupHeight = 700;
				const left = window.screenX + (window.outerWidth - popupWidth) / 2;
				const top = window.screenY + (window.outerHeight - popupHeight) / 2;

				const popup = window.open(
					data.oauth_url,
					"pagbank_oauth",
					`width=${popupWidth},height=${popupHeight},left=${left},top=${top},scrollbars=yes,resizable=yes`,
				);

				if (!popup) {
					throw new Error(
						__(
							"Unable to open the authorization window. Make sure the pop-up blocker is disabled.",
							"pagbank-for-woocommerce",
						),
					);
				}

				let oauthError: string | null = null;

				// Listen for postMessage from popup.
				const messageHandler = (event: MessageEvent): void => {
					const data = event.data as {
						type?: string;
						success?: boolean;
						error?: string;
					};

					if (data?.type !== "pagbank_oauth_callback") {
						return;
					}

					if (!data.success && data.error) {
						oauthError = data.error;
					}
				};

				window.addEventListener("message", messageHandler);

				// Check for popup close.
				const checkPopup = setInterval(() => {
					if (popup.closed) {
						clearInterval(checkPopup);
						window.removeEventListener("message", messageHandler);

						if (oauthError) {
							setConnectError(oauthError);
						}

						setIsConnecting(false);
						setIsModalOpen(false);
						refresh();
					}
				}, 500);
			} catch (err) {
				setConnectError(
					err instanceof Error
						? err.message
						: __("Unknown error.", "pagbank-for-woocommerce"),
				);
				setIsConnecting(false);
			}
		},
		[ajaxUrl, environment, oauthNonce, refresh],
	);

	const errorMessage = error instanceof Error ? error.message : null;
	const displayError = errorMessage || connectError;

	const needsReconnect = Boolean(health?.alert);

	const buttonText = needsReconnect
		? __("Reconnect to PagBank", "pagbank-for-woocommerce")
		: connected
			? __("Connect to another PagBank account", "pagbank-for-woocommerce")
			: __("Connect to a PagBank account", "pagbank-for-woocommerce");

	return (
		<div className="pagbank-connect">
			{displayError && (
				<Notice status="error" isDismissible={false} className="pagbank-connect__error">
					{displayError}
				</Notice>
			)}

			{isLoading ? (
				<div className="pagbank-connect__loading">
					<Spinner />
					<span>{__("Checking your PagBank account...", "pagbank-for-woocommerce")}</span>
				</div>
			) : (
				<div className="pagbank-connect__content">
					{isRefreshing && (
						<div className="pagbank-connect__overlay">
							<Spinner />
						</div>
					)}

					{connected && account_id && (
						<Notice
							status="info"
							isDismissible={false}
							className="pagbank-connect__status"
						>
							<div className="pagbank-connect__account-info">
								<div className="pagbank-connect__account-details">
									<span className="pagbank-connect__account-details-label">
										{__("Account ID:", "pagbank-for-woocommerce")}
									</span>
									<span className="pagbank-connect__account-details-value">
										{account_id}
									</span>
								</div>
								<div className="pagbank-connect__account-details">
									<span className="pagbank-connect__account-details-label">
										{__("Environment:", "pagbank-for-woocommerce")}
									</span>
									<span className="pagbank-connect__account-details-value">
										{environment === "sandbox" &&
											__("Sandbox (testing)", "pagbank-for-woocommerce")}
										{environment === "production" &&
											__("Production", "pagbank-for-woocommerce")}
									</span>
								</div>
								{expires_at && (
									<div className="pagbank-connect__account-details">
										<span className="pagbank-connect__account-details-label">
											{__(
												"Connection valid until:",
												"pagbank-for-woocommerce",
											)}
										</span>
										<span className="pagbank-connect__account-details-value">
											{new Date(expires_at).toLocaleDateString()}
										</span>
									</div>
								)}
								<div className="pagbank-connect__account-details">
									<span className="pagbank-connect__account-details-label">
										{__("Permissions:", "pagbank-for-woocommerce")}
									</span>
									<div className="pagbank-connect__account-details-value">
										<ul className="pagbank-connect__scopes">
											{getScopePermissions(scopes, missing_scopes).map(
												({ scope, label, granted }) => (
													<li key={scope} title={scope}>
														<span
															className={`dashicons ${granted ? "dashicons-yes" : "dashicons-no-alt"}`}
															aria-hidden="true"
														/>
														<span>{label}</span>
														<span className="screen-reader-text">
															{granted
																? __(
																		"Granted",
																		"pagbank-for-woocommerce",
																	)
																: __(
																		"Missing",
																		"pagbank-for-woocommerce",
																	)}
														</span>
													</li>
												),
											)}
										</ul>
									</div>
								</div>
							</div>
						</Notice>
					)}

					{health?.alert && health.message && (
						<Notice
							status={health.alert === "definitive" ? "error" : "warning"}
							isDismissible={false}
							className="pagbank-connect__health-warning"
						>
							{health.message}
						</Notice>
					)}

					{connected && hasMissingScopes && (
						<Notice
							status="warning"
							isDismissible={false}
							className="pagbank-connect__scope-warning"
						>
							{__(
								"We recommend reconnecting to PagBank to get new permissions and features.",
								"pagbank-for-woocommerce",
							)}
						</Notice>
					)}

					<div className="pagbank-connect__actions">
						<Button
							variant="primary"
							onClick={handleOpenModal}
							disabled={isConnecting || isRefreshing}
							className="pagbank-connect__button"
						>
							{buttonText}
						</Button>
						<button
							type="button"
							onClick={refresh}
							disabled={isRefreshing}
							className="pagbank-connect__refresh-button"
							title={__("Refresh status", "pagbank-for-woocommerce")}
							aria-label={__("Refresh status", "pagbank-for-woocommerce")}
						>
							<svg
								xmlns="http://www.w3.org/2000/svg"
								viewBox="0 0 24 24"
								width="16"
								height="16"
								fill="currentColor"
								aria-hidden="true"
							>
								<path d="M17.65 6.35A7.958 7.958 0 0 0 12 4c-4.42 0-7.99 3.58-7.99 8s3.57 8 7.99 8c3.73 0 6.84-2.55 7.73-6h-2.08A5.99 5.99 0 0 1 12 18c-3.31 0-6-2.69-6-6s2.69-6 6-6c1.66 0 3.14.69 4.22 1.78L13 11h7V4l-2.35 2.35z" />
							</svg>
						</button>
					</div>
				</div>
			)}

			<ConnectModal
				isOpen={isModalOpen}
				onClose={handleCloseModal}
				environment={environment}
				onConnect={handleConnect}
				isLoading={isConnecting}
			/>
		</div>
	);
};
