// The dependency tool against core's link tools, the cycle guard and the board. Started by mcp.sh.
import {readFileSync} from 'node:fs';
import assert from 'node:assert/strict';

const seed = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const origin = 'http://127.0.0.1:' + Number(process.env.MCP_TEST_PORT);
const {a, b, c, hidden, project: project_id} = seed;

async function rpc(as, method, params = {}) {
    const res = await fetch(origin + '/mcp', {
        method: 'POST', redirect: 'error', signal: AbortSignal.timeout(60000),
        headers: {'Content-Type': 'application/json', Authorization: 'Bearer ' + seed.tokens[as]},
        body: JSON.stringify({jsonrpc: '2.0', id: 1, method, params})
    });
    assert.equal(res.status, 200, method + ' HTTP ' + res.status);
    return res.json();
}
async function call(as, name, args) {
    const {result, error} = await rpc(as, 'tools/call', {name, arguments: args});
    if (error) return {error: error.message};
    return result.isError ? {error: result.content[0].text} : JSON.parse(result.content[0].text);
}

// A signed-in web session, without a browser.
async function signIn(name) {
    const jar = {};
    const go = async (url, options = {}) => {
        const res = await fetch(new URL(url, origin), {redirect: 'manual', ...options,
            headers: {...options.headers, Cookie: Object.entries(jar).map(pair => pair.join('=')).join('; ')}});
        for (const cookie of res.headers.getSetCookie()) {
            const [, key, value] = cookie.match(/^([^=]+)=([^;]*)/);
            jar[key] = value;
        }
        return res;
    };
    const login = await (await go('/?controller=AuthController&action=login')).text();
    const csrf_token = login.match(/name="csrf_token" value="([^"]+)"/)[1];
    const res = await go('/?controller=AuthController&action=check', {
        method: 'POST', body: new URLSearchParams({csrf_token, username: name, password: seed.users[name].password})
    });
    assert.equal(res.status, 302, name + ' did not sign in');
    return go;
}

const status = (as, action, args) => call(as, 'dependency_status', {action, ...args});
const blocked = async (as = 'reader') => status(as, 'blocked', {project_id});
const link = (task_id, opposite_task_id) => call('member', 'create_task_link', {task_id, opposite_task_id, link_id: seed.blocked_by});
const links = async task_id => JSON.stringify(await call('member', 'get_all_task_links', {task_id}));

for (const as of ['reader', 'member']) {
    const tool = (await rpc(as, 'tools/list')).result.tools.find(({name}) => name === 'dependency_status');
    assert.equal(tool.annotations.title, 'Task dependency status');
    assert.equal(tool.annotations.readOnlyHint, true);
    const bytes = JSON.stringify(tool.inputSchema).length;
    assert.ok(bytes < 5000);
    console.log('PASS', as, 'token sees dependency_status, schema', bytes, 'bytes');
}

const web = await signIn('member');
async function badges() {
    const res = await web('/?' + new URLSearchParams({controller: 'BoardViewController', action: 'show', project_id}));
    assert.equal(res.status, 200);
    return (await res.text()).match(/dep-badge dep-blocked/g)?.length ?? 0;
}
const before = await blocked();
assert.deepEqual(before, {links_configured: true, total: 1, tasks: [
    {task_id: c, title: 'Announce', column: 'Backlog', assignee: null, open_blockers: 1, blockers: [], hidden_blockers: 1},
], next_offset: null});
assert.equal(await badges(), 1);
console.log('PASS a blocker in a private project is counted and not named');

assert.deepEqual(await status('reader', 'check_link', {task_id: b, blocked_by_task_id: a}), {would_create_cycle: false, links_configured: true});
await link(b, a);
assert.match(await links(b), /Design/);
const after = await blocked();
assert.deepEqual(after.tasks.map(({task_id, blockers}) => [task_id, blockers]), [[b, [{task_id: a, title: 'Design', project_id}]], [c, []]]);
assert.equal(await badges(), 2);
console.log('PASS linked with create_task_link: the tool lists both blocked tasks and the board has both badges');

assert.deepEqual(await status('reader', 'check_link', {task_id: a, blocked_by_task_id: b}), {would_create_cycle: true, links_configured: true});
const links_before = await links(a);
await link(a, b);
assert.equal(await links(a), links_before);
assert.deepEqual(await blocked(), after);
console.log('PASS check_link said the link closes a cycle, and the guard removed it');

assert.deepEqual(await blocked('viewer'), after);
const denied = {error: 'Access denied'};
assert.deepEqual(await blocked('stranger'), denied);
assert.deepEqual(await status('stranger', 'check_link', {task_id: a, blocked_by_task_id: b}), denied);
assert.deepEqual(await status('member', 'check_link', {task_id: a, blocked_by_task_id: hidden}), denied);
assert.deepEqual(await status('member', 'check_link', {task_id: hidden, blocked_by_task_id: a}), denied);
assert.deepEqual(await status('member', 'blocked', {project_id: 99999}), denied);
for (const limit of [0, 101]) assert.ok((await status('member', 'blocked', {project_id, limit})).error);
console.log('PASS viewer reads, stranger and foreign tasks are denied, bad limits are refused');

const closed = await call('member', 'close_task', {task_id: a});
assert.ok(!closed?.error, JSON.stringify(closed));
assert.deepEqual(await blocked(), before);
assert.equal(await badges(), 1);
console.log('PASS closing the blocker takes its task off the list and off the board');
