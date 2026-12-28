import {
	constants,
	createPrivateKey,
	createPublicKey,
	generateKeyPairSync,
	privateDecrypt,
} from "node:crypto";
import { ApiError } from "./errors.ts";

export interface CardData {
	number: string;
	securityCode: string;
	expMonth: string;
	expYear: string;
	holder: string;
}

export const generatePrivateKey = () =>
	generateKeyPairSync("rsa", {
		modulusLength: 2048,
		publicKeyEncoding: { type: "spki", format: "der" },
		privateKeyEncoding: { type: "pkcs8", format: "pem" },
	}).privateKey;

/** The Base64 X.509 key PagBank hands to its browser SDK. */
export const publicKeyOf = (privateKey: string) =>
	createPublicKey(createPrivateKey(privateKey))
		.export({ type: "spki", format: "der" })
		.toString("base64");

/** Opens what PagSeguro.encryptCard() produced: `number;cvv;month;year;holder;timestamp`. */
export function decryptCard(privateKey: string, encrypted: string): CardData {
	let parts: string[] = [];

	try {
		parts = privateDecrypt(
			{ key: privateKey, padding: constants.RSA_PKCS1_PADDING },
			Buffer.from(encrypted, "base64"),
		)
			.toString("utf8")
			.split(";");
	} catch {
		// Handled below: a card encrypted with another key can also decrypt to garbage.
	}

	const [number = "", securityCode = "", expMonth = "", expYear = "", holder = ""] = parts;

	if (!/^\d{13,19}$/.test(number)) {
		// PagBank does not say which field it is.
		throw new ApiError(400, [{ code: "40002", description: "invalid_parameter" }]);
	}

	return { number, securityCode, expMonth, expYear, holder };
}
