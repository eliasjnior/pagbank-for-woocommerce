import { execFileSync } from "node:child_process";
import { mock, mockOrder, php } from "./helpers.ts";

export const VENDOR_1 = "ACCO_00000000-0000-0000-0000-000000000001";
export const VENDOR_2 = "ACCO_00000000-0000-0000-0000-000000000002";
export const STORE = "ACCO_00000000-0000-0000-0000-000000000100";

export const marketplace = (name: "dokan" | "wcfm" | "off") =>
	execFileSync("./scripts/marketplace.sh", [name], { stdio: ["ignore", "pipe", "pipe"] });

/** Percentage of each sale that stays with the store. */
export const setStoreCommission = (name: "dokan" | "wcfm", percentage: number) =>
	php(
		name === "dokan"
			? `( new \\WeDevs\\Dokan\\Commission\\Settings\\GlobalSetting( 0 ) )->save( array( 'type' => 'fixed', 'percentage' => '${percentage}', 'flat' => '0' ) );`
			: `update_option( 'wcfm_commission_options', array( 'commission_percent' => '${100 - percentage}' ) + get_option( 'wcfm_commission_options' ) );`,
	);

async function receiversOf(id: number) {
	const charge = (await mockOrder(id)).charges?.[0].id;
	const splits = await mock<
		Array<{
			charge_id: string;
			receivers: Array<{
				account: { id: string };
				amount: { value: number };
				refunded?: number;
			}>;
		}>
	>("GET", "splits");

	return splits.find(({ charge_id }) => charge_id === charge)?.receivers ?? [];
}

/** What each account received of the charge of an order. */
export const receivedBy = async (id: number): Promise<Record<string, number>> =>
	Object.fromEntries(
		(await receiversOf(id)).map(({ account, amount }) => [account.id, amount.value]),
	);

/** What the refunds of an order took from each account. */
export const debitedFrom = async (id: number): Promise<Record<string, number>> =>
	Object.fromEntries(
		(await receiversOf(id)).map(({ account, refunded = 0 }) => [account.id, refunded]),
	);

/** What the vendor can withdraw. PagBank already paid the vendor, so a sale must not change it. */
export const dokanBalance = (vendor: string) =>
	Number(
		php(
			`echo dokan()->vendor->get( get_user_by( 'login', '${vendor}' )->ID )->get_balance( false );`,
		),
	);

const wcfmRows = (columns: string, table: string, where: string) =>
	php(
		`global $wpdb; echo implode( PHP_EOL, $wpdb->get_col( "SELECT ${columns} FROM {$wpdb->prefix}${table} WHERE ${where} ORDER BY ID" ) );`,
	)
		.split("\n")
		.filter(Boolean);

/** Each commission WCFM wrote for the order, in cents, and whether it is still owed. */
export const wcfmCommissions = (id: number) =>
	wcfmRows(
		"CONCAT( ROUND( total_commission * 100 ), ' ', withdraw_status )",
		"wcfm_marketplace_orders",
		`order_id = ${id}`,
	);

/** Each payout recorded in WCFM for the order, in cents. */
export const wcfmPayouts = (id: number) =>
	wcfmRows(
		"CONCAT( ROUND( withdraw_amount * 100 ), ' ', withdraw_status )",
		"wcfm_marketplace_withdraw_request",
		`order_ids = '${id}'`,
	);
