/** Query parameter that makes an address unique, for the caches that ignore the headers of the answers. */
export const getUniqueParam = (): { _: string } => ({ _: String(Date.now()) });
