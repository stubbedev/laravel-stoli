/**
 * Behaviour check for the shipped runtime modules — run with `node tests/runtime.test.mjs`
 * after `npm ci --prefix tests/typescript`.
 *
 * The modules are published verbatim into consumer projects, so they are transpiled from
 * resources/ with the TypeScript compiler rather than copied, keeping this file honest
 * about what actually ships.
 */
import assert from 'node:assert';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const dependencies = createRequire(new URL('./typescript/', import.meta.url));
const tsc = join(dirname(dependencies.resolve('typescript/package.json')), 'bin', 'tsc');
const axiosUrl = pathToFileURL(dependencies.resolve('axios')).href;
const build = mkdtempSync(join(tmpdir(), 'stoli-runtime-'));
process.on('exit', () => rmSync(build, { recursive: true, force: true }));

const MODULES = ['stoli', 'stoli-fetch', 'stoli-axios', 'stoli-tanstack'];

execFileSync(
	process.execPath,
	[
		tsc,
		'--outDir',
		build,
		'--target',
		'es2022',
		'--module',
		'esnext',
		'--moduleResolution',
		'bundler',
		'--noCheck',
		...MODULES.map((module) => fileURLToPath(new URL(`../resources/${module}.ts`, import.meta.url))),
	],
	{ stdio: 'inherit' },
);

const load = (module) => {
	const outputText = readFileSync(join(build, `${module}.js`), 'utf8');

	writeFileSync(join(build, `${module}.mjs`), outputText.replaceAll("from './stoli'", "from './stoli.mjs'").replaceAll("from 'axios'", `from '${axiosUrl}'`));

	return import(pathToFileURL(join(build, `${module}.mjs`)).href);
};

const { RouteService, createRoute, serializeQuery, flattenParameters, requester, url, urlFunction, setRootUrl, isValidationErrors, createBroadcast } = await load('stoli');
const { createRouter, StoliHttpError } = await load('stoli-fetch');
const { createRouter: createAxiosRouter } = await load('stoli-axios');
const { default: axios } = await import(axiosUrl);
const { createQueries } = await load('stoli-tanstack');
const { QueryClient } = await import(pathToFileURL(dependencies.resolve('@tanstack/query-core')).href);

const routes = {
	'users.show': { uri: 'users/{user}', host: null, methods: ['get'] },
	'users.update': { uri: 'users/{user}', host: null, methods: ['put'] },
	'files.show': { uri: 'files/{path}', host: null, methods: ['get'] },
	'posts.index': { uri: 'posts/{page?}', host: null, methods: ['get'] },
	'tenant.home': { uri: '{tenant}/home', host: null, methods: ['get'] },
	search: { uri: 'search', host: null, methods: ['get', 'post'] },
	'tenant.dashboard': { uri: 'dashboard', host: 'https://{account}.example.test', domain: true, methods: ['get'] },
};
const route = createRoute({ routes });

// Query values are encoded; arrays go out in the shape Laravel reads back as an array
assert.strictEqual(route('search', { q: 'a b&c=d' }), '/search?q=a+b%26c%3Dd');
assert.strictEqual(route('search', { tags: ['x', 'y z'] }), '/search?tags%5B%5D=x&tags%5B%5D=y+z');
assert.strictEqual(route('search', { q: 'x', empty: null, gone: undefined }), '/search?q=x');

// Booleans go out as 1/0, which Laravel's `boolean` rule accepts; 'false' would fail it
assert.strictEqual(route('search', { active: false, archived: true }), '/search?active=0&archived=1');

// Nested structures use PHP's bracket notation; structured list items get an index
assert.strictEqual(
	decodeURIComponent(serializeQuery({ filter: { name: 'x', tags: ['a'] }, rows: [{ id: 1, on: true }] })),
	'filter[name]=x&filter[tags][]=a&rows[0][id]=1&rows[0][on]=1',
);

// Dates are sent as ISO strings, not in the local format
assert.strictEqual(route('search', { at: new Date(0) }), '/search?at=1970-01-01T00%3A00%3A00.000Z');

// Files survive flattening untouched, for multipart bodies
const file = new Blob(['x']);
assert.deepStrictEqual(flattenParameters({ file, meta: { n: 1 } }), [['file', file], ['meta[n]', '1']]);

// Path values are encoded
assert.strictEqual(route('files.show', { path: 'my report.pdf' }), '/files/my%20report.pdf');

// generateFullURL leaves the caller's object alone...
const params = { user: 1, q: 'hi' };
assert.strictEqual(route('users.show', params), '/users/1?q=hi');
assert.deepStrictEqual(params, { user: 1, q: 'hi' }, 'generateFullURL must not mutate');

// ...and so does resolve, which hands back what the path did not take
const kept = { user: 1, name: 'x' };
const service = new RouteService({ routes });
assert.deepStrictEqual(service.resolve('users.show', kept), { url: '/users/1', rest: { name: 'x' } });
assert.deepStrictEqual(kept, { user: 1, name: 'x' }, 'resolve must not mutate');

// Parameters are optional when the route has no required ones
assert.deepStrictEqual(service.resolve('posts.index'), { url: '/posts', rest: {} });
assert.throws(() => service.resolve('users.show'), /Missing required parameter "user"/);

// A key inherited from Object.prototype is not a parameter
assert.throws(() => route('users.show', Object.create({ user: 1 })), /Missing required parameter "user"/);

// has() only knows the routes themselves
assert.strictEqual(service.has('users.show'), true);
assert.strictEqual(service.has('toString'), false);

// Parameters in the route domain are filled in and consumed like path parameters
assert.strictEqual(route('tenant.dashboard', { account: 'acme', tab: 'x' }), 'https://acme.example.test/dashboard?tab=x');
assert.throws(() => route('tenant.dashboard'), /Missing required parameter "account"/);

// A rootUrl replaces the default host, but not a route's own domain
const proxied = createRoute({ routes, rootUrl: 'http://localhost:8000' });
assert.strictEqual(proxied('search'), 'http://localhost:8000/search');
assert.strictEqual(proxied('tenant.dashboard', { account: 'acme' }), 'https://acme.example.test/dashboard');

// rootUrl with or without a trailing slash
assert.strictEqual(new RouteService({ routes, rootUrl: 'https://api.test/' }).generateFullURL('search'), 'https://api.test/search');
assert.strictEqual(new RouteService({ routes, rootUrl: 'https://api.test' }).generateFullURL('search'), 'https://api.test/search');

// A route's URL comes with its method; one answering to several takes the method first
assert.deepStrictEqual(route.definition('users.show', { user: 1, tab: 'x' }), { url: '/users/1?tab=x', method: 'get' });
assert.deepStrictEqual(route.definition('search', 'post', { q: 'x' }), { url: '/search?q=x', method: 'post' });
assert.deepStrictEqual(proxied.definition('search', 'get'), { url: 'http://localhost:8000/search', method: 'get' });
assert.throws(() => route.definition('search', 'delete'), /Route search does not answer to delete, only to: get, post/);
assert.throws(() => route.definition('nope'), /Not found route: nope/);

// A form sends GET and POST itself, and any other method as a POST spoofing it
assert.deepStrictEqual(route.form('users.show', { user: 1 }), { action: '/users/1', method: 'get' });
assert.deepStrictEqual(route.form('search', 'post'), { action: '/search', method: 'post' });
assert.deepStrictEqual(route.form('users.update', { user: 1 }), { action: '/users/1?_method=PUT', method: 'post' });
assert.deepStrictEqual(new RouteService({ routes }).form('users.update', { user: 1, tab: 'x' }), { action: '/users/1?tab=x&_method=PUT', method: 'post' });

// A missing required parameter throws instead of shipping a literal {user} in the URL
assert.throws(() => route('users.show', {}), /Missing required parameter "user" for route: users\.show/);
assert.throws(() => route('users.show', { user: null }), /Missing required parameter/);

// Optional parameters: given, and absent (the segment goes with it)
assert.strictEqual(route('posts.index', { page: 2 }), '/posts/2');
assert.strictEqual(route('posts.index'), '/posts');

// A parameter at the start of the uri keeps its position
assert.strictEqual(route('tenant.home', { tenant: 'acme' }), '/acme/home');

// Unknown route still throws
assert.throws(() => route('nope'), /Not found route: nope/);

// The request core: query for GET and DELETE, body for the rest
const prepare = requester({ routes });
assert.deepStrictEqual(prepare('get', 'users.show', { user: 1, q: 'x' }), { method: 'get', url: '/users/1', query: { q: 'x' }, body: null });
assert.deepStrictEqual(prepare('post', 'users.show', { user: 1, name: 'x' }), { method: 'post', url: '/users/1', query: {}, body: { name: 'x' } });

// A body holding a file is multipart, flattened the way PHP reads it back
const multipart = prepare('post', 'users.show', { user: 1, file, meta: { on: true } });
assert.ok(multipart.body instanceof FormData);
assert.deepStrictEqual([...multipart.body.keys()], ['file', 'meta[on]']);
assert.strictEqual(multipart.body.get('meta[on]'), '1');

// A PUT or PATCH carrying files is a POST spoofing its method
const spoofed = prepare('put', 'users.show', { user: 1, file });
assert.strictEqual(spoofed.method, 'post');
assert.strictEqual(spoofed.body.get('_method'), 'PUT');
assert.strictEqual(prepare('put', 'users.show', { user: 1, name: 'x' }).method, 'put');

// A raw FormData fills the path and keeps the rest, repeated keys included
const form = new FormData();
form.append('user', '7');
form.append('files[]', 'a');
form.append('files[]', 'b');
const fromForm = prepare('post', 'users.show', form);
assert.strictEqual(fromForm.url, '/users/7');
assert.deepStrictEqual([...fromForm.body.entries()], [['files[]', 'a'], ['files[]', 'b']]);

// The fetch router: JSON in and out, Laravel's headers, the query serialized like route()
const calls = [];
const respond = (status, body, type = 'application/json') => async (url, init) => {
	calls.push({ url, init });
	return new Response(body, { status, headers: body === null ? {} : { 'Content-Type': type } });
};

const fetched = await createRouter(routes, { fetch: respond(200, '{"id":1}') }).get('users.show', { user: 1, tags: ['a'] });
assert.deepStrictEqual(fetched.data, { id: 1 });
assert.strictEqual(fetched.status, 200);
assert.strictEqual(calls.at(-1).url, '/users/1?tags%5B%5D=a');
assert.strictEqual(calls.at(-1).init.method, 'GET');
assert.strictEqual(calls.at(-1).init.headers.get('Accept'), 'application/json');
assert.strictEqual(calls.at(-1).init.headers.get('X-Requested-With'), 'XMLHttpRequest');
assert.strictEqual(calls.at(-1).init.body, null);

await createRouter(routes, { fetch: respond(204, null), init: { headers: { 'X-Default': '1' } } }).post('users.show', { user: 1, name: 'x' }, { headers: { 'X-Call': '1' } });
assert.strictEqual(calls.at(-1).init.body, '{"name":"x"}');
assert.strictEqual(calls.at(-1).init.headers.get('Content-Type'), 'application/json');
assert.strictEqual(calls.at(-1).init.headers.get('X-Default'), '1');
assert.strictEqual(calls.at(-1).init.headers.get('X-Call'), '1');

const empty = await createRouter(routes, { fetch: respond(204, null) }).delete('users.show', { user: 1 });
assert.strictEqual(empty.data, undefined);

// Outside 2xx it throws, like axios, with the response at hand
await assert.rejects(
	createRouter(routes, { fetch: respond(422, '{"message":"invalid"}') }).post('users.show', { user: 1 }),
	(error) => error instanceof StoliHttpError && error.response.status === 422 && error.response.data.message === 'invalid',
);

// The axios router makes the same requests through the instance it is given
const sent = [];
const client = axios.create({
	adapter: async (config) => {
		sent.push(config);
		return { data: { id: 1 }, status: 200, statusText: 'OK', headers: {}, config };
	},
});
const viaAxios = createAxiosRouter(routes, { client });

assert.deepStrictEqual((await viaAxios.get('users.show', { user: 1, tags: ['a'] })).data, { id: 1 });
assert.strictEqual(sent.at(-1).method, 'get');
assert.strictEqual(axios.getUri(sent.at(-1)), '/users/1?tags%5B%5D=a');

await viaAxios.patch('users.show', { user: 1, file });
assert.strictEqual(sent.at(-1).method, 'post');
assert.strictEqual(sent.at(-1).url, '/users/1');
assert.strictEqual(sent.at(-1).data.get('_method'), 'PATCH');

await viaAxios.post('users.show', { user: 1, name: 'x' });
assert.strictEqual(sent.at(-1).data, '{"name":"x"}');

// Hooks behave alike on both routers: $succeeding responds 200, $failing fails, $transport
// is the options the last request went out with
const checkHooks = async (succeeding, failing, transport) => {
	const log = [];
	const watch = (label) => ({
		onSuccess: ({ name, response }) => {
			log.push(`${label} success ${name} ${response.status}`);
		},
		onError: ({ name, error }) => {
			log.push(`${label} error ${name} ${error === undefined ? '' : 'error'}`);
		},
		onSettled: ({ method }) => {
			log.push(`${label} settled ${method}`);
		},
	});

	// The router's hooks in the order registered, then the call's own, with the call at hand
	const removeFirst = succeeding.hooks(watch('a'));
	succeeding.hooks(watch('b'));
	let succeeded;
	const response = await succeeding.get('users.show', { user: 1 }, { hooks: { ...watch('call'), onSuccess: (event) => void (succeeded = event) } });
	assert.deepStrictEqual(response.data, { id: 1 });
	assert.deepStrictEqual(succeeded, { name: 'users.show', method: 'get', params: { user: 1 }, response });
	assert.strictEqual(succeeded.response, response, 'the response the call resolves to');
	assert.deepStrictEqual(log.splice(0), ['a success users.show 200', 'b success users.show 200', 'a settled get', 'b settled get', 'call settled get']);
	assert.strictEqual('hooks' in transport(), false, 'the hooks are not sent');

	// Removing hooks is idempotent and leaves the others in place
	removeFirst();
	removeFirst();
	await succeeding.get('users.show', { user: 1 });
	assert.deepStrictEqual(log.splice(0), ['b success users.show 200', 'b settled get']);

	// The same hooks registered twice run twice, and are removed one registration at a time
	const twice = watch('c');
	const removeOnce = succeeding.hooks(twice);
	succeeding.hooks(twice);
	removeOnce();
	await succeeding.get('users.show', { user: 1 });
	assert.deepStrictEqual(log.splice(0), ['b success users.show 200', 'c success users.show 200', 'b settled get', 'c settled get']);

	// A failed call runs onError and onSettled, and still rejects with its own error
	failing.hooks(watch('a'));
	let failure;
	await assert.rejects(failing.post('users.show', { user: 1 }, { hooks: { onError: ({ error }) => void (failure = error) } }), (error) => error === failure);
	assert.deepStrictEqual(log.splice(0), ['a error users.show error', 'a settled post']);

	// So does a call that cannot be made at all
	await assert.rejects(failing.get('users.show', {}), /Missing required parameter "user"/);
	assert.deepStrictEqual(log.splice(0), ['a error users.show error', 'a settled get']);

	// A hook returning a promise is awaited before the next and before the call resolves
	await succeeding.get('users.show', { user: 1 }, {
		hooks: {
			onSuccess: () => new Promise((resolve) => setTimeout(() => resolve(log.push('slow')), 5)),
			onSettled: () => void log.push('after'),
		},
	});
	assert.deepStrictEqual(log.splice(0), ['b success users.show 200', 'c success users.show 200', 'slow', 'b settled get', 'c settled get', 'after']);

	// A hook that throws rejects the call with what it threw, and onSettled still runs
	const thrown = new Error('hook failed');
	await assert.rejects(
		succeeding.get('users.show', { user: 1 }, {
			hooks: {
				onSuccess: () => {
					throw thrown;
				},
				onSettled: () => void log.push('settled ran'),
			},
		}),
		(error) => error === thrown,
	);
	assert.strictEqual(log.splice(0).at(-1), 'settled ran');
};

// Hooks registered while a call is in flight wait for the next call
let late;
const registering = createRouter(routes, {
	fetch: async () => {
		registering.hooks({ onSuccess: () => void (late = 'ran') });
		return new Response('{}', { status: 200, headers: { 'Content-Type': 'application/json' } });
	},
});
await registering.get('users.show', { user: 1 });
assert.strictEqual(late, undefined);

await checkHooks(createRouter(routes, { fetch: respond(200, '{"id":1}') }), createRouter(routes, { fetch: respond(500, '{"message":"x"}') }), () => calls.at(-1).init);
await checkHooks(
	createAxiosRouter(routes, { client }),
	createAxiosRouter(routes, {
		client: axios.create({
			adapter: async (config) => {
				throw new axios.AxiosError('failed', 'ERR_BAD_RESPONSE', config, null, { data: {}, status: 500, statusText: '', headers: {}, config });
			},
		}),
	}),
	() => sent.at(-1),
);

// The per-route URL functions build on url(), which setRootUrl() points elsewhere
const show = { uri: 'users/{user}', host: 'https://app.test', methods: ['get'] };
assert.strictEqual(url('users.show', show, { user: 1, q: 'x' }), 'https://app.test/users/1?q=x');
setRootUrl('http://localhost:8000');
assert.strictEqual(url('users.show', show, { user: 1 }), 'http://localhost:8000/users/1');
assert.strictEqual(url('tenant.dashboard', routes['tenant.dashboard'], { account: 'a' }), 'https://a.example.test/dashboard', 'a domain stays');
setRootUrl(null);
assert.strictEqual(url('users.show', show, { user: 1 }), 'https://app.test/users/1');
assert.throws(() => url('users.show', show), /Missing required parameter "user"/);

// A URL function builds its URL, and its URL with the method or as a form, on the same root
const usersUpdate = urlFunction('users.update', { uri: 'users/{user}', host: 'https://app.test', methods: ['put'] });
assert.strictEqual(usersUpdate({ user: 1 }), 'https://app.test/users/1');
setRootUrl('http://localhost:8000');
assert.deepStrictEqual(usersUpdate.definition({ user: 1 }), { url: 'http://localhost:8000/users/1', method: 'put' });
setRootUrl(null);
assert.deepStrictEqual(usersUpdate.form({ user: 1 }), { action: 'https://app.test/users/1?_method=PUT', method: 'post' });
const anyOf = urlFunction('search', { uri: 'search', host: null, methods: ['get', 'post'] });
assert.deepStrictEqual(anyOf.form('get', { q: 'x' }), { action: '/search?q=x', method: 'get' });
assert.throws(() => anyOf.definition({ q: 'x' }), /does not answer to \[object Object\]/);

// Broadcast channels are named with their parameters filled in, and joined the way their type says
const { channel, subscribe } = createBroadcast({ 'orders.{order}': 'private', 'rooms.{room}': 'presence', news: 'public' });
assert.strictEqual(channel('orders.{order}', { order: 7 }), 'orders.7');
assert.strictEqual(channel('news'), 'news');
assert.throws(() => channel('orders.{order}', {}), /Missing required parameter "order" for channel: orders\.\{order\}/);

const joined = [];
const fakeEcho = Object.fromEntries(
	['channel', 'private', 'join'].map((method) => [
		method,
		(name) => ({
			listen: (event, callback) => joined.push([method, name, 'listen', event, callback]),
			stopListening: (event, callback) => joined.push([method, name, 'stop', event, callback]),
		}),
	]),
);
const onShipped = () => {};
const order = subscribe(fakeEcho, 'orders.{order}', { order: 7 }).listen('App\\Events\\OrderShipped', onShipped).stopListening('order.status');
assert.strictEqual(order.name, 'orders.7');
subscribe(fakeEcho, 'rooms.{room}', { room: 'lobby' }).listen('message', onShipped);
subscribe(fakeEcho, 'news').listen('posted', onShipped);
assert.deepStrictEqual(joined, [
	['private', 'orders.7', 'listen', '.App\\Events\\OrderShipped', onShipped],
	['private', 'orders.7', 'stop', '.order.status', undefined],
	['join', 'rooms.lobby', 'listen', '.message', onShipped],
	['channel', 'news', 'listen', '.posted', onShipped],
]);
assert.throws(() => subscribe(fakeEcho, 'nope'), /Not found channel: nope/);

// A failed validation is recognized by its body, for both routers
const invalid = { message: 'The name field is required.', errors: { name: ['The name field is required.'] } };
assert.strictEqual(isValidationErrors(invalid), true);
assert.strictEqual(isValidationErrors({ message: 'x' }), false);
assert.strictEqual(isValidationErrors(null), false);

try {
	await createRouter(routes, { fetch: respond(422, JSON.stringify(invalid)) }).post('users.show', { user: 1 });
	assert.fail('a 422 throws');
} catch (error) {
	assert.deepStrictEqual(createRouter(routes).validationErrors('users.show', error), invalid);
}

try {
	await createRouter(routes, { fetch: respond(500, '{"message":"x"}') }).post('users.show', { user: 1 });
} catch (error) {
	assert.strictEqual(createRouter(routes).validationErrors('users.show', error), null, 'only a 422 is a failed validation');
}

const failing = axios.create({
	adapter: async (config) => {
		const error = new axios.AxiosError('invalid', 'ERR_BAD_REQUEST', config, null, { data: invalid, status: 422, statusText: '', headers: {}, config });
		throw error;
	},
});

try {
	await createAxiosRouter(routes, { client: failing }).post('users.show', { user: 1 });
	assert.fail('a 422 throws');
} catch (error) {
	assert.deepStrictEqual(createAxiosRouter(routes).validationErrors('users.show', error), invalid);
}

assert.strictEqual(createAxiosRouter(routes).validationErrors('users.show', new Error('x')), null);

// Query keys are the route name split on dots, behind the namespace, followed by the parameters
const queried = [];
const queryRouter = createRouter(routes, {
	fetch: async (url, init) => {
		queried.push({ url, init });
		return new Response('{"id":1}', { status: 200, headers: { 'Content-Type': 'application/json' } });
	},
});
const { stoliQuery, stoliKey } = createQueries(queryRouter.get, []);
assert.deepStrictEqual(stoliQuery('users.show', { user: 1 }).queryKey, ['users', 'show', { user: 1 }]);
assert.deepStrictEqual(stoliQuery('search').queryKey, ['search', {}]);
assert.deepStrictEqual(stoliKey('users'), ['users']);
assert.deepStrictEqual(stoliKey('users.show', { user: 1 }), ['users', 'show', { user: 1 }]);
assert.deepStrictEqual(createQueries(queryRouter.get, ['admin']).stoliKey('users.show', { user: 1 }), ['admin', 'users', 'show', { user: 1 }]);

const queryClient = new QueryClient();
assert.deepStrictEqual(await queryClient.fetchQuery(stoliQuery('users.show', { user: 1, q: 'x' })), { id: 1 });
assert.strictEqual(queried.at(-1).url, '/users/1?q=x');
assert.strictEqual(queried.at(-1).init.method, 'GET');
assert.ok(queried.at(-1).init.signal instanceof AbortSignal, 'the query signal is passed to the request');
assert.deepStrictEqual(queryClient.getQueryData(stoliKey('users.show', { q: 'x', user: 1 })), { id: 1 });

await queryClient.invalidateQueries({ queryKey: stoliKey('users') });
assert.strictEqual(queryClient.getQueryState(stoliKey('users.show', { user: 1, q: 'x' })).isInvalidated, true);

let aborted = null;
const hanging = createQueries(
	createRouter(routes, {
		fetch: (_url, init) =>
			new Promise((_resolve, reject) => {
				init.signal.addEventListener('abort', () => {
					aborted = init.signal.aborted;
					reject(init.signal.reason);
				});
			}),
	}).get,
	[],
);
const pending = queryClient.fetchQuery(hanging.stoliQuery('posts.index'));
await new Promise((resolve) => setTimeout(resolve, 0));
await queryClient.cancelQueries({ queryKey: hanging.stoliKey('posts') });
await assert.rejects(pending);
assert.strictEqual(aborted, true, 'cancelling the query aborts the request');

const axiosQueries = createQueries(viaAxios.get, []);
assert.deepStrictEqual(await queryClient.fetchQuery(axiosQueries.stoliQuery('files.show', { path: 'a' })), { id: 1 });
assert.ok(sent.at(-1).signal instanceof AbortSignal, 'the axios router passes the query signal on');

console.log('resources/stoli.ts, resources/stoli-fetch.ts, resources/stoli-axios.ts, resources/stoli-tanstack.ts: ok');
