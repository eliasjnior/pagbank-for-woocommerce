import { randomBytes } from "node:crypto";
import { Hono } from "hono";
import { cors } from "hono/cors";
import { findTestCard } from "../cards.ts";
import { authenticate, readJson, type Services } from "../context.ts";
import { STATUS } from "../contract.ts";
import { invalidParameter, notFound, unauthorized } from "../errors.ts";
import { decryptCard, publicKeyOf } from "../keys.ts";
import { newId } from "../store.ts";

/** Payload the SDK sends back when the customer refuses its sandbox confirm() challenge. */
const REFUSED =
	"eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.e30.Et9HFtf9R3GEMA0IICOfFMVXY7kkTX1wr4qCyhIf58U";
const ACCEPTED = "mock-challenge-accepted";
const SESSION_PREFIX = "mock-session-";

/** The service behind PagBank's browser SDK, whose requests carry the session as Authorization. */
export function threedsRoutes({ store }: Services) {
	const app = new Hono().basePath("/checkout-sdk");

	app.use("*", cors());

	app.post("/sessions", (c) => {
		authenticate(c, store);

		return c.json(
			{
				session: SESSION_PREFIX + randomBytes(32).toString("hex"),
				expires_at: Date.now() + 30 * 60 * 1000,
			},
			STATUS.threedsSession,
		);
	});

	app.use("*", async (c, next) => {
		if (!c.req.header("authorization")?.startsWith(SESSION_PREFIX)) {
			throw unauthorized();
		}

		await next();
	});

	app.get("/public-key", (c) => c.json({ publicKey: publicKeyOf(store.state.private_key) }));

	app.post("/3ds/authentications", async (c) => {
		const body = (await readJson(c)) as {
			paymentMethod?: { card?: { encrypted?: string; id?: string } };
			customer?: { phones?: unknown[] };
			amount?: { value?: number };
		};

		if (!body.customer?.phones?.length) {
			throw invalidParameter("customer.phones");
		}

		if (!Number.isInteger(body.amount?.value)) {
			throw invalidParameter("amount.value");
		}

		const { encrypted, id: cardId } = body.paymentMethod?.card ?? {};

		if (cardId && !store.state.cards[cardId]) {
			throw invalidParameter("paymentMethod.card.id");
		}

		const { number } = cardId
			? store.state.cards[cardId]
			: decryptCard(store.state.private_key, encrypted ?? "");
		const { threeds } = store.state.settings;
		const behaviour = threeds === "card" ? findTestCard(number).threeds : threeds;
		const id = newId("3DS");
		const traceId = randomBytes(8).toString("hex");

		if (behaviour === "change_payment_method") {
			return c.json({ id, status: "CHANGE_PAYMENT_METHOD", traceId });
		}

		store.state.threeds[id] = {
			status: "NOT_AUTHENTICATED",
			brand: findTestCard(number).brand,
			behaviour,
		};
		store.save();

		return c.json({
			id,
			status: "REQUIRE_INITIALIZATION",
			traceId,
			initialization: { bin: number.slice(0, 6), jwt: "mock-initialization" },
		});
	});

	const complete = (id: string, status: string) => {
		const authentication = store.state.threeds[id];

		if (!authentication) {
			throw notFound("3DS authentication");
		}

		authentication.status = status;
		store.save();

		return { id, status: "AUTH_FLOW_COMPLETED", authenticationStatus: status };
	};

	app.post("/3ds/authentications/:id", (c) => {
		const id = c.req.param("id");

		switch (store.state.threeds[id]?.behaviour) {
			case "not_supported":
				return c.json({ status: "AUTH_NOT_SUPPORTED" });
			case "challenge":
			case "not_authenticated":
				return c.json({
					id,
					status: "REQUIRE_CHALLENGE",
					challenge: {
						acsUrl: "https://acs.invalid",
						payload: ACCEPTED,
						transactionId: "",
						brand: store.state.threeds[id].brand,
					},
				});
			default:
				return c.json(complete(id, "AUTHENTICATED"));
		}
	});

	app.patch("/3ds/authentications/:id", async (c) => {
		const id = c.req.param("id");
		const { jwt } = (await readJson(c)) as { jwt?: string };

		if (jwt !== ACCEPTED && jwt !== REFUSED) {
			throw invalidParameter("jwt");
		}

		const authenticated =
			jwt === ACCEPTED && store.state.threeds[id]?.behaviour !== "not_authenticated";

		return c.json(complete(id, authenticated ? "AUTHENTICATED" : "NOT_AUTHENTICATED"));
	});

	return app;
}
