/**
 * Steps to authorize the store with Apple.
 *
 * @package PagBank_WooCommerce
 */

import { ExternalLink, Notice, Spinner } from "@wordpress/components";
import { createInterpolateElement } from "@wordpress/element";
import { __, sprintf } from "@wordpress/i18n";
import { useWatch } from "react-hook-form";
import { useFormContext } from "../../context";
import { useApplePaySetupQuery } from "../../hooks/useApplePaySetup";
import type { Environment } from "../../schemas/settings";
import { CopyableCode, SettingsCard } from "../common";
import { CertificateStep } from "./CertificateStep";
import { DomainStep } from "./DomainStep";

export const ApplePaySetup = () => {
	const { form } = useFormContext();
	const environment = useWatch({ control: form.control, name: "environment" }) as Environment;
	const { data: status, error } = useApplePaySetupQuery(environment);

	return (
		<SettingsCard title={__("Authorize the store with Apple", "pagbank-for-woocommerce")}>
			<p>
				{environment === "production"
					? __(
							"These steps are for the production environment. They require an Apple Developer Program account, which Apple charges yearly.",
							"pagbank-for-woocommerce",
						)
					: __(
							"These steps are for the sandbox environment. They require an Apple Developer Program account, which Apple charges yearly. Production has its own certificates: use another Merchant ID for it.",
							"pagbank-for-woocommerce",
						)}
			</p>

			{error && (
				<Notice status="error" isDismissible={false}>
					{error.message}
				</Notice>
			)}

			{!status && !error && <Spinner />}

			{status && (
				<>
					{status.problems.length > 0 ? (
						<Notice status="warning" isDismissible={false}>
							<strong>
								{__(
									"Apple Pay stays hidden at checkout until you finish the certificates:",
									"pagbank-for-woocommerce",
								)}
							</strong>
							<ul className="pagbank-settings-list">
								{status.problems.map((problem) => (
									<li key={problem}>{problem}</li>
								))}
							</ul>
						</Notice>
					) : (
						<Notice status="success" isDismissible={false}>
							{sprintf(
								/* translators: %s: Apple Merchant ID. */
								__("Certificates ready for %s.", "pagbank-for-woocommerce"),
								status.merchant_id ?? "",
							)}
						</Notice>
					)}

					<ol className="pagbank-apple-pay-steps">
						<li>
							<h3>{__("Merchant ID", "pagbank-for-woocommerce")}</h3>
							<p>
								{__(
									"In the Apple Developer portal, open Identifiers and create a Merchant ID. The next steps happen inside it.",
									"pagbank-for-woocommerce",
								)}
							</p>
							<ExternalLink href="https://developer.apple.com/account/resources/identifiers/list/merchant">
								{__("Open the Merchant IDs", "pagbank-for-woocommerce")}
							</ExternalLink>
						</li>
						<li>
							<h3>
								{__("Payment processing certificate", "pagbank-for-woocommerce")}
							</h3>
							<p>
								{__(
									'Lets PagBank read the payment. Download the request file, upload it under "Apple Pay Payment Processing Certificate" in the portal, and upload here the certificate Apple returns. The plugin sends it to PagBank.',
									"pagbank-for-woocommerce",
								)}
							</p>
							<CertificateStep
								key={environment}
								environment={environment}
								type="processing"
								status={status}
							/>
						</li>
						<li>
							<h3>
								{__("Merchant identity certificate", "pagbank-for-woocommerce")}
							</h3>
							<p>
								{__(
									'Identifies your store to Apple. Do the same with this other request file, under "Apple Pay Merchant Identity Certificate". The private key stays on your server.',
									"pagbank-for-woocommerce",
								)}
							</p>
							<CertificateStep
								key={environment}
								environment={environment}
								type="identity"
								status={status}
							/>
						</li>
						<li>
							<h3>{__("Store domain", "pagbank-for-woocommerce")}</h3>
							<p>
								{createInterpolateElement(
									sprintf(
										/* translators: %s: store domain. */
										__(
											'Under "Merchant Domains", add %s, download the file Apple provides and upload it here. Then click Verify in the portal.',
											"pagbank-for-woocommerce",
										),
										"<domain />",
									),
									{ domain: <CopyableCode value={status.domain} /> },
								)}
							</p>
							<DomainStep
								key={environment}
								environment={environment}
								status={status}
							/>
						</li>
					</ol>
				</>
			)}
		</SettingsCard>
	);
};
