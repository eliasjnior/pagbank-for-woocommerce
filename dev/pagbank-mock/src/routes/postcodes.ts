import { Hono } from "hono";

interface Address {
	street: string;
	neighborhood: string;
	city: string;
	state: string;
}

const ADDRESSES: Record<string, Address> = {
	"01310100": {
		street: "Avenida Paulista",
		neighborhood: "Bela Vista",
		city: "São Paulo",
		state: "SP",
	},
	"20040002": {
		street: "Avenida Rio Branco",
		neighborhood: "Centro",
		city: "Rio de Janeiro",
		state: "RJ",
	},
};

/** A whole city shares this one, and here only BrasilAPI knows it. */
const ONLY_BRASILAPI: Record<string, Address> = {
	"13920000": { street: "", neighborhood: "", city: "Pedreira", state: "SP" },
};

/** The services that find an address by postal code, each under the prefix the mu-plugin adds. */
export function postcodeRoutes() {
	const app = new Hono();

	app.get("/viacep/ws/:cep/json/", (c) => {
		const address = ADDRESSES[c.req.param("cep")];

		return c.json(
			address
				? {
						cep: c.req.param("cep").replace(/(\d{5})/, "$1-"),
						logradouro: address.street,
						complemento: "",
						bairro: address.neighborhood,
						localidade: address.city,
						uf: address.state,
					}
				: { erro: "true" },
		);
	});

	app.get("/brasilapi/api/cep/v1/:cep", (c) => {
		const cep = c.req.param("cep");
		const address = ADDRESSES[cep] ?? ONLY_BRASILAPI[cep];

		return address
			? c.json({ cep, ...address, service: "mock" })
			: c.json(
					{
						name: "CepPromiseError",
						message: "Todos os serviços de CEP retornaram erro.",
						type: "service_error",
					},
					404,
				);
	});

	return app;
}
