/**
 * Google Pay content component for checkout.
 *
 * @package PagBank_WooCommerce
 */

import { decodeEntities } from "@wordpress/html-entities";
import { settings } from "../settings";

export const Content = (): JSX.Element | null =>
	settings.description ? <p>{decodeEntities(settings.description)}</p> : null;
