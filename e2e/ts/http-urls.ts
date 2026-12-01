/**
 * The per-route URL functions against Laravel's own route().
 */
import { usersShow, search, kindsShow, cartRemove } from '../resources/js/generated/api.urls';
import { pagesShow } from '../resources/js/generated/pages.urls';
import { setRootUrl } from '../resources/js/generated/stoli';
import assert from 'node:assert';
import { BASE, sameAsLaravel } from './http';

async function main(): Promise<void> {
	await sameAsLaravel(usersShow({ user: 5 }), 'users.show', { user: 5 });
	await sameAsLaravel(search({ page: 3 }), 'search', { page: 3 });
	await sameAsLaravel(kindsShow({ kind: 'b' }), 'kinds.show', { kind: 'b' });
	await sameAsLaravel(pagesShow({ slug: 'about' }), 'pages.show', { slug: 'about' });

	assert.deepStrictEqual(usersShow.definition({ user: 5 }), { url: usersShow({ user: 5 }), method: 'get' });

	const target = cartRemove.form({ product: 7 });
	assert.strictEqual(target.method, 'post');
	const spoofed = await fetch(new URL(target.action, BASE), { method: target.method.toUpperCase(), headers: { Accept: 'application/json' } });
	assert.strictEqual(spoofed.status, 200, `the form spoofing DELETE responded ${spoofed.status}: ${await spoofed.clone().text()}`);

	setRootUrl('http://proxy.test');
	assert.strictEqual(usersShow({ user: 5 }), 'http://proxy.test/api/users/5');
	setRootUrl(null);

	console.log('http: urls ok');
}

main().catch((error: unknown) => {
	console.error(error);
	process.exit(1);
});
