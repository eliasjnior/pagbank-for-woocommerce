/**
 * One access link in the list.
 *
 * @package PagBank_WooCommerce
 */

import { Button, Notice } from "@wordpress/components";
import { __, sprintf } from "@wordpress/i18n";
import { useRef, useState } from "react";
import { GATEWAY_TITLES } from "../../constants/gateways";
import { useDeleteAccessLink } from "../../hooks/useAccessLinks";
import type { AccessLink } from "../../schemas/settings";
import { formatExpiration } from "./format-expiration";

interface LinkItemProps {
	link: AccessLink;
	onEdit: () => void;
}

export const LinkItem = ({ link, onEdit }: LinkItemProps) => {
	const inputRef = useRef<HTMLInputElement>(null);
	const [isCopied, setIsCopied] = useState(false);
	const [isConfirming, setIsConfirming] = useState(false);
	const deletion = useDeleteAccessLink();

	const copy = async () => {
		inputRef.current?.select();

		try {
			await navigator.clipboard.writeText(link.url);
		} catch {
			// The Clipboard API only exists over HTTPS.
			document.execCommand("copy");
		}

		setIsCopied(true);
	};

	return (
		<div className="pagbank-access-link">
			<strong>{link.title}</strong>
			{link.description && <p>{link.description}</p>}
			<p className="pagbank-access-link__details">
				{link.gateways.map((id) => GATEWAY_TITLES[id] ?? id).join(", ")}
				{" · "}
				{link.is_expired ? (
					<span className="pagbank-access-link__expired">
						{__("Expired", "pagbank-for-woocommerce")}
					</span>
				) : (
					formatExpiration(link.expires_at)
				)}
			</p>
			<input
				ref={inputRef}
				type="text"
				readOnly
				value={link.url}
				aria-label={sprintf(
					/* translators: %s: link title. */
					__("Address of the link %s", "pagbank-for-woocommerce"),
					link.title,
				)}
				onFocus={(event) => event.target.select()}
			/>
			{deletion.error && (
				<Notice status="error" isDismissible={false}>
					{deletion.error.message}
				</Notice>
			)}
			<div className="pagbank-access-link__actions">
				{isConfirming ? (
					<>
						<span>
							{__(
								"Everyone who opened this link loses access. Delete it?",
								"pagbank-for-woocommerce",
							)}
						</span>
						<Button
							variant="primary"
							isDestructive
							isBusy={deletion.isPending}
							disabled={deletion.isPending}
							onClick={() => deletion.mutate(link.id)}
						>
							{__("Delete", "pagbank-for-woocommerce")}
						</Button>
						<Button variant="tertiary" onClick={() => setIsConfirming(false)}>
							{__("Cancel", "pagbank-for-woocommerce")}
						</Button>
					</>
				) : (
					<>
						<Button variant="secondary" onClick={copy}>
							{isCopied
								? __("Copied!", "pagbank-for-woocommerce")
								: __("Copy link", "pagbank-for-woocommerce")}
						</Button>
						<Button variant="tertiary" onClick={onEdit}>
							{__("Edit", "pagbank-for-woocommerce")}
						</Button>
						<Button
							variant="tertiary"
							isDestructive
							onClick={() => setIsConfirming(true)}
						>
							{__("Delete", "pagbank-for-woocommerce")}
						</Button>
					</>
				)}
			</div>
		</div>
	);
};
