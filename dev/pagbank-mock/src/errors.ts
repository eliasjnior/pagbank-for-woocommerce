import type { ContentfulStatusCode } from "hono/utils/http-status";

export interface ErrorMessage {
	code?: string;
	error?: string;
	message?: string;
	description?: string;
	parameter_name?: string;
}

/** An error PagBank would answer with; the app turns it into the response. */
export class ApiError extends Error {
	readonly status: ContentfulStatusCode;
	readonly body: { error_messages: ErrorMessage[] };

	constructor(status: ContentfulStatusCode, messages: ErrorMessage[]) {
		super(messages.map(({ description, message }) => description ?? message).join("; "));
		this.status = status;
		this.body = { error_messages: messages };
	}
}

export const invalidParameter = (parameter: string, description = "invalid_parameter") =>
	new ApiError(400, [{ code: "40002", description, parameter_name: parameter }]);

export const notFound = (what: string) =>
	new ApiError(404, [{ code: "NOT_FOUND", description: `${what} Not Found` }]);

export const unauthorized = () =>
	new ApiError(401, [
		{ code: "UNAUTHORIZED", description: "Invalid credential. Review AUTHORIZATION header" },
	]);

export const invalidGrant = (description: string) =>
	new ApiError(400, [{ code: "41004", error: "invalid_grant", description }]);
