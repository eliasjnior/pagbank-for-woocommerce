/**
 * Shared type definitions for PagBank Card Blocks.
 *
 * @package PagBank_WooCommerce
 */

import type { SandboxCards } from "@/shared/sandbox-cards";

export type CardType = "CREDIT_CARD" | "DEBIT_CARD";

export interface InstallmentPlan {
	installments: number;
	installment_value: number;
	interest_free: boolean;
	title: string;
	amount?: number;
}

export interface SavedCard {
	brand: string;
	last4: string;
	holder: string;
	expiry: string;
}

export interface CardPaymentMethodSettings {
	title: string;
	description: string;
	icon: string;
	logo_url?: string;
	can_guest_checkout?: boolean;
	supports: string[];
	card_public_key: string | null;
	// 3DS settings
	threeds_enabled: boolean;
	threeds_allow_unauthenticated?: boolean;
	api_3ds_session_url: string;
	threeds_nonce: string;
	/** PagBank card id of the saved cards that must go through 3DS, by payment token id. */
	threeds_saved_cards?: Record<string, string>;
	/** Saved cards of the customer, by payment token id. */
	saved_cards?: Record<string, SavedCard>;
	/** Test cards, only in sandbox. */
	sandbox_cards?: SandboxCards | null;
	messages: CardMessages;
	installments_enabled: boolean;
	maximum_installments: number;
	transfer_of_interest_enabled: boolean;
	maximum_installments_interest_free: number;
	installments_plan: InstallmentPlan[];
	api_installments_url: string;
	nonce: string;
	// Subscription support
	cart_has_subscription?: boolean;
}

export interface CardMessages {
	card_unavailable: string;
	invalid_public_key: string;
	invalid_holder_name: string;
	invalid_card_number: string;
	invalid_card_expiry_date: string;
	invalid_security_code: string;
	invalid_encrypted_card: string;
	invalid_card_bin: string;
	installments_error: string;
	// 3DS messages
	threeds_unavailable: string;
	threeds_auth_error: string;
	threeds_change_payment_method: string;
	invalid_cellphone: string;
	threeds_not_supported: string;
}
