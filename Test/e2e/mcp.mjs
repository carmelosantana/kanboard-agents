// Launched by mcp.sh against a new loopback fixture. Never print a token.
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';

const origin = 'http://127.0.0.1:' + Number(process.argv[2]);
const {ids, tokens} = JSON.parse(readFileSync(process.argv[3], 'utf8'));
const OURS = ['agent_roster', 'agent_create', 'agent_disable', 'wip_fix'];
let id = 0;

async function rpc(who, method, params, status = 200) {
    const response = await fetch(origin + '/mcp', {
        method:'POST', redirect:'manual',
        headers:{Authorization:'Bearer ' + tokens[who], 'Content-Type':'application/json', Accept:'application/json, text/event-stream'},
        body:JSON.stringify({jsonrpc:'2.0', id:++id, method, params})
    });
    assert.equal(response.status, status, `${who} ${method}`);
    if (status !== 200) return null;
    const text = await response.text();
    assert.ok(!text.includes('kbmcp_'), 'no reply may carry a token');
    return JSON.parse(text);
}
const listed = async who => (await rpc(who, 'tools/list', {})).result.tools.filter(tool => OURS.includes(tool.name));
const names = async who => (await listed(who)).map(tool => tool.name).sort();
const call = (who, name, args) => rpc(who, 'tools/call', {name, arguments:args});
async function ok(who, name, args) {
    const reply = await call(who, name, args);
    assert.ok(reply.result && !reply.result.isError, `${who} ${name}: ${JSON.stringify(reply.error ?? reply.result)}`);
    return JSON.parse(reply.result.content[0].text);
}
async function refused(who, name, args, pattern) {
    const reply = await call(who, name, args);
    assert.ok(reply.error || reply.result.isError, `${who} ${name} was not refused`);
    assert.match(reply.error?.message ?? reply.result.content[0].text, pattern, `${who} ${name}`);
}
const DENIED = /access denied/i;
const HIDDEN = /unknown tool|not found|not available/i;
const roster = who => ok(who, 'agent_roster', {action:'list'});
const usernames = reply => reply.agents.map(agent => agent.username);

assert.deepEqual(await names('plain'), ['agent_roster', 'wip_fix']);
assert.deepEqual(await names('granted'), ['agent_create', 'agent_roster', 'wip_fix']);
assert.deepEqual(await names('owner'), ['agent_disable', 'agent_roster', 'wip_fix']);
assert.deepEqual(await names('read'), ['agent_roster']);
assert.deepEqual(await names('ownerRead'), ['agent_roster']);
for (const tool of [...await listed('granted'), ...await listed('owner')]) {
    const bytes = Buffer.byteLength(JSON.stringify(tool.inputSchema));
    assert.ok(bytes < 5000, `${tool.name} schema is ${bytes} bytes`);
    if (tool.name === 'agent_disable') {
        assert.equal(tool.annotations.destructiveHint, true);
        assert.ok(tool.inputSchema.required.includes('confirm'));
    }
}
console.log('PASS tools/list per credential, confirm, schemas under 5000 bytes');

assert.deepEqual(usernames(await roster('plain')), ['owner.codex']);
assert.deepEqual(usernames(await roster('read')), ['owner.codex']);
assert.deepEqual(usernames(await roster('granted')), ['owner.claude', 'owner.codex']);
assert.deepEqual(usernames(await roster('ownerRead')), ['owner.claude', 'owner.codex']);
const page = await ok('owner', 'agent_roster', {action:'list', limit:1});
assert.equal(page.next_offset, 1);
assert.equal(page.total, 2);
assert.equal(page.manage_url, 'http://127.0.0.1/agents');
await refused('owner', 'agent_roster', {action:'list', limit:51}, /limit/);
console.log('PASS agent_roster list: self only, approved credential, owner, read-only tokens, paging');

await refused('plain', 'agent_create', {action:'create', kind:'pi'}, HIDDEN);
await refused('owner', 'agent_create', {action:'create', kind:'pi'}, HIDDEN);
await refused('read', 'agent_create', {action:'create', kind:'pi'}, HIDDEN);
await refused('granted', 'agent_create', {action:'create', kind:'invalid/kind'}, /kind/);
const created = await ok('granted', 'agent_create', {action:'create', kind:'pi', label:'QA'});
assert.deepEqual(Object.keys(created).sort(), ['agent_user_id', 'manage_url', 'username']);
assert.equal(created.username, 'owner.pi');
assert.equal((await roster('granted')).agents[0].agent_user_id, created.agent_user_id);
console.log('PASS agent_create create: only the approved credential, newest first in the roster');

const disable = {action:'disable', username:'owner.claude'};
await refused('plain', 'agent_disable', {...disable, confirm:'owner.claude'}, HIDDEN);
await refused('granted', 'agent_disable', {...disable, confirm:'owner.claude'}, HIDDEN);
await refused('ownerRead', 'agent_disable', {...disable, confirm:'owner.claude'}, HIDDEN);
await refused('owner', 'agent_disable', disable, /confirm/);
await refused('owner', 'agent_disable', {...disable, confirm:'owner.codex'}, /confirm/);
for (const username of ['other.pi', 'other', 'owner', 'nobody']) {
    await refused('owner', 'agent_disable', {action:'disable', username, confirm:username}, DENIED);
}
await rpc('claude', 'tools/list', {});
const disabled = await ok('owner', 'agent_disable', {...disable, confirm:'owner.claude'});
assert.deepEqual([disabled.agent_user_id, disabled.is_active, disabled.already_disabled], [ids.claude, false, false]);
await rpc('claude', 'tools/list', {}, 401);
assert.equal((await ok('owner', 'agent_disable', {...disable, confirm:'owner.claude'})).already_disabled, true);
console.log('PASS agent_disable disable: confirm, owner only, foreign names denied, the agent gets 401');

const rows = (await ok('granted', 'wip', {})).rows;
const flagged = task => rows.find(row => row.task_id === task);
assert.equal(flagged(ids.closed).fix.oneclick, true);
const move = {action:'move_to_done', task_id:ids.closed, expected_date_modification:flagged(ids.closed).date_modification};
assert.deepEqual(await ok('granted', 'wip_fix', {...move, expected_date_modification:1}), {ok:false, reason:'changed'});
const moved = await ok('granted', 'wip_fix', move);
assert.deepEqual([moved.ok, moved.task_id, moved.action], [true, ids.closed, 'move_to_done']);
const task = await ok('granted', 'get_task', {task_id:ids.closed});
assert.equal(Number(task.is_active), 0);
assert.equal((await ok('granted', 'wip_fix', move)).ok, false);
const assigned = await ok('granted', 'wip_fix', {action:'assign', task_id:ids.unowned,
    expected_date_modification:flagged(ids.unowned).date_modification, assignee_id:ids.codex});
assert.deepEqual([assigned.ok, assigned.action], [true, 'assign']);
assert.equal(Number((await ok('granted', 'get_task', {task_id:ids.unowned})).owner_id), ids.codex);
await refused('granted', 'wip_fix', {action:'move_to_done', task_id:ids.foreign, expected_date_modification:0}, DENIED);
await refused('read', 'wip_fix', move, HIDDEN);
console.log('PASS wip_fix move_to_done and assign, stale and repeated calls, foreign ticket denied, read-only token refused');

for (const tool of [...await listed('granted'), ...await listed('owner')]) {
    assert.ok(tool.title ?? tool.annotations?.title, `${tool.name} has no title`);
}
console.log('PASS every tool has a title');
