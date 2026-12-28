/**
 * Connect modal component for OAuth flow.
 *
 * @package PagBank_WooCommerce
 */

import { Button, Modal, Spinner } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import type { Environment } from "../../schemas/settings";
import { PlanSelector } from "./PlanSelector";

interface ConnectModalProps {
	isOpen: boolean;
	onClose: () => void;
	environment: Environment;
	onConnect: (applicationId: string) => void;
	isLoading: boolean;
}

export const ConnectModal = ({
	isOpen,
	onClose,
	environment,
	onConnect,
	isLoading,
}: ConnectModalProps) => {
	if (!isOpen) {
		return null;
	}

	const title =
		environment === "sandbox"
			? __("Connect to PagBank (Sandbox)", "pagbank-for-woocommerce")
			: __("Connect to PagBank", "pagbank-for-woocommerce");

	return (
		<Modal title={title} onRequestClose={onClose} className="pagbank-connect-modal">
			{environment === "sandbox" ? (
				<div className="pagbank-connect-modal__sandbox">
					<p>
						{__(
							"You are in test mode, so no fees will be charged. Click the button below to continue.",
							"pagbank-for-woocommerce",
						)}
					</p>
					<Button
						variant="primary"
						onClick={() =>
							onConnect(window.pagbankSettings?.defaultSandboxApplicationId ?? "")
						}
						disabled={isLoading}
						isBusy={isLoading}
					>
						{isLoading ? (
							<>
								<Spinner />
								{__("Loading...", "pagbank-for-woocommerce")}
							</>
						) : (
							__("Continue", "pagbank-for-woocommerce")
						)}
					</Button>
				</div>
			) : (
				<PlanSelector onSelectPlan={onConnect} isLoading={isLoading} />
			)}
		</Modal>
	);
};
