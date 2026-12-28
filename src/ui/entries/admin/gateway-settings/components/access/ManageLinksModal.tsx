/**
 * Modal that lists, creates, edits and deletes access links.
 *
 * @package PagBank_WooCommerce
 */

import { Button, Modal, Notice, Spinner } from "@wordpress/components";
import { __ } from "@wordpress/i18n";
import { useState } from "react";
import { useAccessLinksQuery } from "../../hooks/useAccessLinks";
import type { AccessLink, GatewayId } from "../../schemas/settings";
import { LinkForm } from "./LinkForm";
import { LinkItem } from "./LinkItem";

interface ManageLinksModalProps {
	gatewayId: GatewayId;
	onClose: () => void;
}

export const ManageLinksModal = ({ gatewayId, onClose }: ManageLinksModalProps) => {
	const { data: links, isLoading, error } = useAccessLinksQuery(true);
	const [editing, setEditing] = useState<AccessLink | "new" | null>(null);

	return (
		<Modal
			title={__("Access links", "pagbank-for-woocommerce")}
			onRequestClose={onClose}
			className="pagbank-access-modal"
		>
			{editing ? (
				<LinkForm
					link={editing === "new" ? undefined : editing}
					defaultGateway={gatewayId}
					onDone={() => setEditing(null)}
				/>
			) : (
				<>
					<p>
						{__(
							'A link releases the methods you choose in it, as long as they are set to "People with an access link". Whoever opens it can use them in that browser until the link expires or you delete it.',
							"pagbank-for-woocommerce",
						)}
					</p>

					{isLoading && <Spinner />}

					{error && (
						<Notice status="error" isDismissible={false}>
							{error.message}
						</Notice>
					)}

					{links?.length === 0 && (
						<p>{__("You have no links yet.", "pagbank-for-woocommerce")}</p>
					)}

					{links?.map((link) => (
						<LinkItem key={link.id} link={link} onEdit={() => setEditing(link)} />
					))}

					<Button variant="primary" onClick={() => setEditing("new")}>
						{__("Create link", "pagbank-for-woocommerce")}
					</Button>
				</>
			)}
		</Modal>
	);
};
