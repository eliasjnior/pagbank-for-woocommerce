/**
 * Shared card form: the fields next to the illustrated card.
 *
 * The classic checkout prints the same markup in `CardFormTrait`; both use `card-form.scss`.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";
import { type ReactNode, useState } from "react";
import { detectCardBrand, formatPreviewNumber } from "@/shared/card";
import { formatCardNumber, formatExpiry } from "../utils";
import { CardPreview } from "./CardPreview";
import { SecuritySeal } from "./SecuritySeal";

interface CardFormProps {
	holder: string;
	onHolderChange: (value: string) => void;
	number: string;
	onNumberChange: (value: string) => void;
	expiry: string;
	onExpiryChange: (value: string) => void;
	cvc: string;
	onCvcChange: (value: string) => void;
	logoUrl?: string;
	idPrefix?: string;
	children?: ReactNode;
}

export const CardForm = ({
	holder,
	onHolderChange,
	number,
	onNumberChange,
	expiry,
	onExpiryChange,
	cvc,
	onCvcChange,
	logoUrl,
	idPrefix = "pagbank-card",
	children,
}: CardFormProps): JSX.Element => {
	const [isFlipped, setIsFlipped] = useState(false);
	const brand = detectCardBrand(number);

	return (
		<div className="pagbank-card-form">
			<div className="pagbank-card-form__layout">
				<CardPreview
					brand={brand}
					number={formatPreviewNumber(number)}
					holder={holder}
					expiry={expiry}
					cvc={cvc}
					isFlipped={isFlipped}
				/>

				<div className="pagbank-card-form__fields">
					<div className="pagbank-card-group">
						<div className="pagbank-card-cell pagbank-card-cell--number">
							<label htmlFor={`${idPrefix}-number`}>
								{__("Card number", "pagbank-for-woocommerce")}
							</label>
							<input
								type="text"
								id={`${idPrefix}-number`}
								value={number}
								onChange={(e) => onNumberChange(formatCardNumber(e.target.value))}
								placeholder="0000 0000 0000 0000"
								autoComplete="cc-number"
								inputMode="numeric"
								maxLength={19}
								aria-required="true"
								required
							/>
							<span
								className="pagbank-card-brand"
								data-brand={brand}
								aria-hidden="true"
							/>
						</div>

						<div className="pagbank-card-cell pagbank-card-cell--holder">
							<label htmlFor={`${idPrefix}-holder`}>
								{__("Name on card", "pagbank-for-woocommerce")}
							</label>
							<input
								type="text"
								id={`${idPrefix}-holder`}
								value={holder}
								onChange={(e) => onHolderChange(e.target.value)}
								placeholder={__("As shown on the card", "pagbank-for-woocommerce")}
								autoComplete="cc-name"
								aria-required="true"
								required
							/>
						</div>

						<div className="pagbank-card-cell pagbank-card-cell--half">
							<label htmlFor={`${idPrefix}-expiry`}>
								{__("Expiry", "pagbank-for-woocommerce")}
							</label>
							<input
								type="text"
								id={`${idPrefix}-expiry`}
								value={expiry}
								onChange={(e) =>
									onExpiryChange(formatExpiry(e.target.value, expiry))
								}
								placeholder={__("MM/YY", "pagbank-for-woocommerce")}
								autoComplete="cc-exp"
								inputMode="numeric"
								maxLength={5}
								aria-required="true"
								required
							/>
						</div>

						<div className="pagbank-card-cell pagbank-card-cell--half">
							<label htmlFor={`${idPrefix}-cvc`}>
								{__("CVV", "pagbank-for-woocommerce")}
							</label>
							<input
								type="text"
								id={`${idPrefix}-cvc`}
								value={cvc}
								onChange={(e) =>
									onCvcChange(e.target.value.replace(/\D/g, "").substring(0, 4))
								}
								onFocus={() => setIsFlipped(true)}
								onBlur={() => setIsFlipped(false)}
								placeholder="123"
								autoComplete="cc-csc"
								inputMode="numeric"
								maxLength={4}
								aria-required="true"
								required
							/>
						</div>
					</div>

					{children}

					<SecuritySeal logoUrl={logoUrl} />
				</div>
			</div>
		</div>
	);
};
