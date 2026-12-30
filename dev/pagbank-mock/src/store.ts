import { randomBytes, randomUUID } from "node:crypto";
import { existsSync, mkdirSync, readFileSync, renameSync, writeFileSync } from "node:fs";
import { dirname } from "node:path";
import type { ThreeDSBehaviour } from "./cards.ts";
import { generatePrivateKey } from "./keys.ts";

export type ChargeStatus =
	"AUTHORIZED" | "PAID" | "IN_ANALYSIS" | "DECLINED" | "CANCELED" | "WAITING";

export interface Link {
	rel: string;
	href: string;
	media: string;
	type: string;
}

export interface Charge {
	id: string;
	reference_id?: string;
	status: ChargeStatus;
	created_at: string;
	paid_at?: string;
	description?: string;
	amount: {
		value: number;
		currency: string;
		summary: { total: number; paid: number; refunded: number };
		[key: string]: unknown;
	};
	payment_response?: Record<string, unknown>;
	payment_method: Record<string, unknown> & { type: string };
	links: Link[];
	[key: string]: unknown;
}

export interface Order {
	id: string;
	reference_id: string;
	created_at: string;
	charges?: Charge[];
	notification_urls: string[];
	links: Link[];
	[key: string]: unknown;
}

export interface Split {
	id: string;
	charge_id: string;
	method: string;
	receivers: Array<{
		account: { id: string };
		amount: { value: number };
		type: "PRIMARY" | "SECONDARY";
		custody: "NONE" | "HELD" | "RELEASED";
		refunded?: number;
	}>;
	/** A refund named who to debit. */
	customized?: boolean;
}

export interface Checkout {
	id: string;
	status: "ACTIVE" | "INACTIVE" | "EXPIRED" | "PAID";
	total: number;
	request: Record<string, unknown>;
	order_id?: string;
	created_at: string;
}

export interface Token {
	access_token: string;
	refresh_token: string;
	account_id: string;
	scope: string;
	expires_at: number;
}

export interface StoredCard {
	id: string;
	number: string;
	brand: string;
	exp_month: string;
	exp_year: string;
	holder: string;
}

/** What the next matching request answers instead of the normal result. */
export interface Fault {
	id: string;
	label: string;
	method: string;
	/** Regular expression tested against the path. */
	path: string;
	remaining: number;
	status?: number;
	body?: unknown;
	delay_ms?: number;
	/** Card charges only: decline, or approve with another status. */
	charge?: { status: ChargeStatus; code: string; message?: string; reason_code?: string };
}

export interface LogEntry {
	id: number;
	at: string;
	kind: "api" | "webhook";
	method: string;
	path: string;
	status: number;
	request: unknown;
	response: unknown;
}

export interface Settings {
	/** Follow the amounts of PagBank's Pix and boleto simulator instead of staying WAITING. */
	simulator: boolean;
	/** Send webhooks on their own; the dashboard can always resend. */
	webhooks: boolean;
	/** The sandbox answers GET /charges/{id} with an empty 400; turn off to answer 200. */
	charge_lookup_fails: boolean;
	/** 0 means no limit. */
	max_split_receivers: number;
	/** Overrides the behaviour of the test card. */
	threeds: ThreeDSBehaviour | "card";
}

export interface State {
	private_key: string;
	settings: Settings;
	orders: Record<string, Order>;
	checkouts: Record<string, Checkout>;
	splits: Record<string, Split>;
	cards: Record<string, StoredCard>;
	tokens: Record<string, Token>;
	codes: Record<
		string,
		{ account_id: string; scope: string; redirect_uri: string; challenge: string }
	>;
	threeds: Record<string, { status: string; brand: string; behaviour: ThreeDSBehaviour }>;
	idempotency: Record<string, { hash: string; status: number; body: unknown }>;
	faults: Fault[];
	log: LogEntry[];
	log_id: number;
}

export const DEFAULT_SETTINGS: Settings = {
	simulator: false,
	webhooks: true,
	charge_lookup_fails: true,
	max_split_receivers: 0,
	threeds: "card",
};

const LOG_SIZE = 300;

const emptyState = (private_key: string, tokens: State["tokens"] = {}): State => ({
	private_key,
	settings: { ...DEFAULT_SETTINGS },
	orders: {},
	checkouts: {},
	splits: {},
	cards: {},
	tokens,
	codes: {},
	threeds: {},
	idempotency: {},
	faults: [],
	log: [],
	log_id: 0,
});

export const newId = (prefix: string) => `${prefix}_${randomUUID().toUpperCase()}`;

/** In-memory state, written to a file so orders survive a restart and can still be refunded. */
export class Store {
	state: State;
	private readonly file?: string;
	private timer?: NodeJS.Timeout;

	constructor(file?: string) {
		this.file = file;
		this.state =
			file && existsSync(file)
				? { ...emptyState(""), ...JSON.parse(readFileSync(file, "utf8")) }
				: emptyState(generatePrivateKey());
	}

	/** Keeps the key and the tokens: the connected store holds both. */
	reset() {
		this.state = emptyState(this.state.private_key, this.state.tokens);
		this.save();
	}

	save() {
		if (!this.file || this.timer) {
			return;
		}

		this.timer = setTimeout(() => this.flush(), 100);
		this.timer.unref();
	}

	flush() {
		clearTimeout(this.timer);
		this.timer = undefined;

		if (this.file) {
			mkdirSync(dirname(this.file), { recursive: true });
			writeFileSync(`${this.file}.tmp`, JSON.stringify(this.state));
			renameSync(`${this.file}.tmp`, this.file);
		}
	}

	issueToken(account_id: string, scope: string): Token {
		const token = {
			access_token: `mock-${randomBytes(48).toString("base64url")}`,
			refresh_token: `mock-${randomBytes(48).toString("base64url")}`,
			account_id,
			scope,
			expires_at: Date.now() + TOKEN_LIFETIME * 1000,
		};

		this.state.tokens[token.access_token] = token;
		this.save();

		return token;
	}

	findCharge(id: string) {
		for (const order of Object.values(this.state.orders)) {
			const charge = order.charges?.find((candidate) => candidate.id === id);

			if (charge) {
				return { order, charge };
			}
		}

		return undefined;
	}

	log(entry: Omit<LogEntry, "id" | "at">) {
		this.state.log_id += 1;
		this.state.log.unshift({ id: this.state.log_id, at: new Date().toISOString(), ...entry });
		this.state.log.length = Math.min(this.state.log.length, LOG_SIZE);
		this.save();
	}
}

/** One year, in seconds, like the tokens PagBank Connect issues. */
export const TOKEN_LIFETIME = 31_536_000;
