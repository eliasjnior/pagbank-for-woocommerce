/**
 * Installments select component.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import type { InstallmentPlan } from "../../shared";

interface InstallmentsSelectProps {
	id: string;
	value: string;
	onChange: (value: string) => void;
	plans: InstallmentPlan[];
	isLoading: boolean;
	disabled?: boolean;
	/** Whether the plans depend on a card number that was not typed yet. Undefined when they never do. */
	needsCardNumber?: boolean;
}

export const InstallmentsSelect = ({
	id,
	value,
	onChange,
	plans,
	isLoading,
	disabled = false,
	needsCardNumber,
}: InstallmentsSelectProps): JSX.Element => {
	return (
		<div className="pagbank-field-installments">
			<label htmlFor={id}>{__("Installments", "pagbank-for-woocommerce")}</label>
			<select
				id={id}
				value={value}
				onChange={(e) => onChange(e.target.value)}
				disabled={isLoading || disabled || needsCardNumber}
				aria-describedby={needsCardNumber ? `${id}-hint` : undefined}
			>
				{isLoading ? (
					<option value="1">{__("Loading...", "pagbank-for-woocommerce")}</option>
				) : plans.length > 0 ? (
					plans.map((plan) => (
						<option key={plan.installments} value={plan.installments}>
							{plan.title}
						</option>
					))
				) : (
					<>
						<option value="1">{needsCardNumber ? "" : "1x"}</option>
						{!needsCardNumber && value !== "1" && (
							<option value={value}>{value}x</option>
						)}
					</>
				)}
			</select>
			{needsCardNumber !== undefined && (
				<small
					id={`${id}-hint`}
					className={`pagbank-installments-hint${needsCardNumber ? " is-visible" : ""}`}
				>
					{__("Type the card number to see the installments.", "pagbank-for-woocommerce")}
				</small>
			)}
		</div>
	);
};
