/**
 * Illustrated card, for a card being typed or a saved one.
 *
 * @package PagBank_WooCommerce
 */

import { __ } from "@wordpress/i18n";

interface CardPreviewProps {
	brand: string;
	number: string;
	holder: string;
	expiry: string;
	cvc?: string;
	isFlipped?: boolean;
}

export const CardPreview = ({
	brand,
	number,
	holder,
	expiry,
	cvc = "",
	isFlipped = false,
}: CardPreviewProps): JSX.Element => (
	<div className="pagbank-card-form__preview" aria-hidden="true">
		<div className={`pagbank-card-preview${isFlipped ? " is-flipped" : ""}`} data-brand={brand}>
			<div className="pagbank-card-preview__card">
				<div className="pagbank-card-preview__face">
					<div className="pagbank-card-preview__top">
						<span className="pagbank-card-preview__chip" />
						<span className="pagbank-card-preview__brand" />
					</div>
					<div className="pagbank-card-preview__number">{number}</div>
					<div className="pagbank-card-preview__bottom">
						<span className="pagbank-card-preview__holder">
							{holder.trim() || __("Name on card", "pagbank-for-woocommerce")}
						</span>
						<span className="pagbank-card-preview__expiry">
							{expiry || __("MM/YY", "pagbank-for-woocommerce")}
						</span>
					</div>
				</div>
				<div className="pagbank-card-preview__face pagbank-card-preview__face--back">
					<div className="pagbank-card-preview__strip" />
					<div className="pagbank-card-preview__cvc">{cvc || "•••"}</div>
				</div>
			</div>
		</div>
	</div>
);
