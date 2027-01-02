/**
 * Button that uploads one of the Apple Pay setup files.
 *
 * @package PagBank_WooCommerce
 */

import { Button, FormFileUpload, Notice } from "@wordpress/components";
import { useApplePayUpload } from "../../hooks/useApplePaySetup";
import type { Environment } from "../../schemas/settings";

const MAX_FILE_SIZE = 70_000;

interface UploadButtonProps {
	environment: Environment;
	target: Parameters<typeof useApplePayUpload>[1];
	label: string;
	tooLargeMessage: string;
	accept?: string;
	isDisabled?: boolean;
}

export const UploadButton = ({
	environment,
	target,
	label,
	tooLargeMessage,
	accept,
	isDisabled = false,
}: UploadButtonProps) => {
	const upload = useApplePayUpload(environment, target);
	const isTooLarge = (upload.variables?.size ?? 0) > MAX_FILE_SIZE;

	return (
		<>
			<FormFileUpload
				accept={accept}
				onChange={(event) => {
					const file = event.currentTarget.files?.[0];

					if (file) {
						upload.mutate(file);
					}

					// Lets the admin pick the same file again after an error.
					event.currentTarget.value = "";
				}}
				render={({ openFileDialog }) => (
					<Button
						__next40pxDefaultSize
						variant="secondary"
						isBusy={upload.isPending}
						disabled={isDisabled || upload.isPending}
						onClick={openFileDialog}
					>
						{label}
					</Button>
				)}
			/>
			{upload.error && (
				<Notice status="error" isDismissible={false}>
					{isTooLarge ? tooLargeMessage : upload.error.message}
				</Notice>
			)}
		</>
	);
};
