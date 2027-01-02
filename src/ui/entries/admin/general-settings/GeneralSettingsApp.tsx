/**
 * General settings screen.
 *
 * @package PagBank_WooCommerce
 */

import { Button, Notice, Spinner } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import { type FormEvent, useMemo, useState } from "react";
import { SettingsNav } from "../gateway-settings/components/common";
import { useWooCommerceFormDisable } from "../gateway-settings/hooks/useWooCommerceFormDisable";
import { MasksCard, PhoneCountryCard, PostcodeLookupCard } from "./CheckoutHelpCards";
import { FieldGroupCard } from "./FieldGroupCard";
import { PaidStatusCard, PendingCheckCard, WebhookTestCard } from "./PaymentConfirmationCards";
import {
	type CheckoutSettings,
	type PersonTypes,
	toSettings,
	useCheckoutSettingsMutation,
	useCheckoutSettingsQuery,
} from "./useCheckoutSettings";

/** The person type of the fields that no customer of the store would see. */
const NOT_SOLD_TO: Record<PersonTypes, string[]> = {
	both: [],
	individual: ["2"],
	company: ["1"],
};

const errorMessage = (error: unknown): string =>
	error && typeof error === "object" && "message" in error
		? String(error.message)
		: __("Unable to load the settings.", "pagbank-for-woocommerce");

export const GeneralSettingsApp = () => {
	const { data, error: fetchError } = useCheckoutSettingsQuery();
	const mutation = useCheckoutSettingsMutation();
	const [draft, setDraft] = useState<CheckoutSettings | null>(null);

	const saved = useMemo(() => (data ? toSettings(data) : null), [data]);
	const settings = draft ?? saved;
	const isDirty = draft !== null && JSON.stringify(draft) !== JSON.stringify(saved);
	const error = fetchError ?? mutation.error;

	useWooCommerceFormDisable(isDirty);

	const onSubmit = async (event: FormEvent) => {
		event.preventDefault();

		if (draft) {
			await mutation.mutateAsync(draft).then(
				() => setDraft(null),
				// The error stays in the mutation, which renders it.
				() => undefined,
			);
		}
	};

	if (!data || !settings) {
		return (
			<div
				className={`pagbank-gateway-settings pagbank-gateway-settings--${error ? "error" : "loading"}`}
			>
				{error ? (
					<Notice status="error" isDismissible={false}>
						{errorMessage(error)}
					</Notice>
				) : (
					<>
						<Spinner />
						<span>{__("Loading settings...", "pagbank-for-woocommerce")}</span>
					</>
				)}
			</div>
		);
	}

	return (
		<form className="pagbank-gateway-settings" onSubmit={onSubmit}>
			<div className="pagbank-gateway-settings__header">
				<div className="pagbank-gateway-settings__title-row">
					<h1 className="pagbank-gateway-settings__title">
						{__("General settings", "pagbank-for-woocommerce")}
					</h1>
					<img
						src={`${window.pagbankSettings?.pluginUrl ?? ""}/dist/images/logos/logo-pagbank.png`}
						alt="PagBank"
						className="pagbank-gateway-settings__logo"
						height={24}
					/>
				</div>
				<SettingsNav current="general" />
			</div>

			<div className="pagbank-gateway-settings__section">
				<h2>{__("Payment confirmation", "pagbank-for-woocommerce")}</h2>
				<p>
					{__(
						"How your store learns that an order was paid, and what happens to the order then.",
						"pagbank-for-woocommerce",
					)}
				</p>
			</div>

			<div className="pagbank-gateway-settings__content">
				<WebhookTestCard />
				<PendingCheckCard
					settings={settings}
					disabled={mutation.isPending}
					onChange={setDraft}
				/>
				<PaidStatusCard
					statuses={data.paid_statuses}
					settings={settings}
					disabled={mutation.isPending}
					onChange={setDraft}
				/>
			</div>

			<div className="pagbank-gateway-settings__section">
				<h2>{__("Checkout", "pagbank-for-woocommerce")}</h2>
				<p>
					{__(
						"The fields customers in Brazil fill in at checkout and in their account. Other countries do not see them. Leave a name empty to use the default one.",
						"pagbank-for-woocommerce",
					)}
				</p>
			</div>

			<div className="pagbank-gateway-settings__content">
				{data.groups
					.filter((group) => !NOT_SOLD_TO[settings.person_types].includes(group.for))
					.map((group) => (
						<FieldGroupCard
							key={group.id}
							group={group}
							settings={settings}
							disabled={mutation.isPending}
							onChange={setDraft}
						/>
					))}
				<PostcodeLookupCard
					provider={data.lookup_provider}
					settings={settings}
					disabled={mutation.isPending}
					onChange={setDraft}
				/>
				<PhoneCountryCard
					providers={data.mask_providers}
					settings={settings}
					disabled={mutation.isPending}
					onChange={setDraft}
				/>
				<MasksCard
					providers={data.mask_providers}
					settings={settings}
					disabled={mutation.isPending}
					onChange={setDraft}
				/>
			</div>

			<div className="pagbank-gateway-settings__actions">
				<Button
					type="submit"
					variant="primary"
					disabled={!isDirty || mutation.isPending}
					isBusy={mutation.isPending}
				>
					{mutation.isPending
						? __("Saving...", "pagbank-for-woocommerce")
						: __("Save changes", "pagbank-for-woocommerce")}
				</Button>

				{isDirty && (
					<Button
						variant="secondary"
						onClick={() => setDraft(null)}
						disabled={mutation.isPending}
					>
						{__("Discard changes", "pagbank-for-woocommerce")}
					</Button>
				)}
			</div>

			{error && (
				<Notice
					status="error"
					isDismissible={false}
					className="pagbank-gateway-settings__save-error"
				>
					{errorMessage(error)}
				</Notice>
			)}
			{mutation.isSuccess && !isDirty && (
				<Notice
					status="success"
					isDismissible={false}
					className="pagbank-gateway-settings__saved"
				>
					{__("Settings saved.", "pagbank-for-woocommerce")}
				</Notice>
			)}
		</form>
	);
};
