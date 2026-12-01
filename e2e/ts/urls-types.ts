/**
 * Compiled with types.ts when the scenario generates per-route URL functions.
 */
import { usersShow, search, cartRemove } from '../resources/js/generated/api.urls';
import { pagesShow } from '../resources/js/generated/pages.urls';

usersShow({ user: 1 });
search();
pagesShow({ slug: 'about' });
// @ts-expect-error a numeric constraint takes no text
usersShow({ user: 'x' });

const target: { action: string; method: 'post' } = cartRemove.form({ product: 1 });
const definition: { url: string; method: 'delete' } = cartRemove.definition({ product: 1 });
// @ts-expect-error a route answering to one method takes no method
usersShow.definition('get', { user: 1 });
export { target, definition };
