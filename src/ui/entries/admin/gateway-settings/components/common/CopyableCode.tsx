/**
 * Inline code with a discreet button to copy it.
 *
 * @package PagBank_WooCommerce
 */

import { Button } from "@wordpress/components";
import { __, _x } from "@wordpress/i18n";
import { useEffect, useRef, useState } from "react";

interface CopyableCodeProps {
	value: string;
}

export const CopyableCode = ({ value }: CopyableCodeProps) => {
	const codeRef = useRef<HTMLElement>(null);
	const [isCopied, setIsCopied] = useState(false);

	useEffect(() => {
		if (!isCopied) {
			return;
		}

		const timeout = setTimeout(() => setIsCopied(false), 2000);

		return () => clearTimeout(timeout);
	}, [isCopied]);

	const copy = async () => {
		try {
			await navigator.clipboard.writeText(value);
		} catch {
			// The Clipboard API only exists over HTTPS.
			if (codeRef.current) {
				window.getSelection()?.selectAllChildren(codeRef.current);
			}

			if (!document.execCommand("copy")) {
				return;
			}
		}

		setIsCopied(true);
	};

	return (
		<span className="pagbank-copyable-code">
			<code ref={codeRef}>{value}</code>
			<Button
				className="pagbank-copyable-code__button"
				size="small"
				icon={isCopied ? "yes" : "admin-page"}
				iconSize={16}
				label={
					isCopied
						? __("Copied!", "pagbank-for-woocommerce")
						: _x("Copy", "copy to clipboard", "pagbank-for-woocommerce")
				}
				onClick={copy}
			/>
		</span>
	);
};
