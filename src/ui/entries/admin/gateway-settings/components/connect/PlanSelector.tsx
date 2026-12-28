/**
 * Plan selector component for production environment.
 *
 * @package PagBank_WooCommerce
 */

import { Button } from "@wordpress/components";
import { __ } from "@wordpress/i18n";

interface Plan {
	id: string;
	title: string;
	features: string[];
}

interface PlanSelectorProps {
	onSelectPlan: (applicationId: string) => void;
	isLoading: boolean;
}

const PLANS: Plan[] = [
	{
		id: "31241905-5426-4f88-a140-4416a2cab404",
		title: __("Get paid in 14 days", "pagbank-for-woocommerce"),
		features: [
			__("No monthly or setup fee", "pagbank-for-woocommerce"),
			__("4.39% + R$ 0.40 on credit, in full or in installments", "pagbank-for-woocommerce"),
			__("0.99% on Pix, received on D0", "pagbank-for-woocommerce"),
			__("R$ 2.99 on boleto, received on D2", "pagbank-for-woocommerce"),
			__("Get paid early whenever you want for +2.99%", "pagbank-for-woocommerce"),
		],
	},
	{
		id: "c8672afd-abbb-4c47-a95d-7cf9cd4cee76",
		title: __("Get paid in 30 days", "pagbank-for-woocommerce"),
		features: [
			__("No monthly or setup fee", "pagbank-for-woocommerce"),
			__("3.79% + R$ 0.40 on credit, in full or in installments", "pagbank-for-woocommerce"),
			__("0.99% on Pix, received on D0", "pagbank-for-woocommerce"),
			__("R$ 2.99 on boleto, received on D2", "pagbank-for-woocommerce"),
			__("Get paid early whenever you want for +2.99%", "pagbank-for-woocommerce"),
		],
	},
];

const OWN_CONDITION_ID = "f2ad0df4-4e52-4cef-97b2-4fcf1405ab9a";

export const PlanSelector = ({ onSelectPlan, isLoading }: PlanSelectorProps) => {
	return (
		<div className="pagbank-plan-selector">
			<p className="pagbank-plan-selector__intro">
				{__(
					"To connect the payment method, you need a PagBank account.",
					"pagbank-for-woocommerce",
				)}{" "}
				<a
					href="https://cadastro.pagseguro.uol.com.br/"
					target="_blank"
					rel="noopener noreferrer"
				>
					{__(
						"If you don't have an account yet, click here to create one.",
						"pagbank-for-woocommerce",
					)}
				</a>
			</p>

			<p className="pagbank-plan-selector__choose">
				{__(
					"Choose the receiving plan that best fits your business:",
					"pagbank-for-woocommerce",
				)}
			</p>

			<div className="pagbank-plan-selector__plans">
				{PLANS.map((plan) => (
					<div key={plan.id} className="pagbank-plan-selector__plan">
						<h4 className="pagbank-plan-selector__plan-title">{plan.title}</h4>
						<ul className="pagbank-plan-selector__plan-features">
							{plan.features.map((feature) => (
								<li key={feature}>{feature}</li>
							))}
						</ul>
						<Button
							variant="primary"
							onClick={() => onSelectPlan(plan.id)}
							disabled={isLoading}
							isBusy={isLoading}
						>
							{__("Choose this one", "pagbank-for-woocommerce")}
						</Button>
					</div>
				))}
			</div>

			<div className="pagbank-plan-selector__own-condition">
				<Button
					variant="secondary"
					onClick={() => onSelectPlan(OWN_CONDITION_ID)}
					disabled={isLoading}
				>
					{__(
						"I have already negotiated my own commercial terms with PagBank",
						"pagbank-for-woocommerce",
					)}
				</Button>
			</div>
		</div>
	);
};
