// Launched by agent-tokens.sh against a new loopback fixture. Never print or save a token.
import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {execFileSync} from 'node:child_process';
import {join} from 'node:path';

const {chromium} = createRequire(import.meta.url)(process.env.PLAYWRIGHT || 'playwright');
const origin = 'http://127.0.0.1:' + Number(process.argv[2]);
const browser = await chromium.launch();
let page = await browser.newPage();
page.setDefaultTimeout(6500);
// Exercise Copy without ever writing to the workstation clipboard.
function mockClipboard() {
    let copied = '';
    Object.defineProperty(navigator, 'clipboard', {value:{
        writeText: async value => { copied = value; },
        readText: async () => copied
    }});
}
await page.addInitScript(mockClipboard);
const errors = [];
page.on('pageerror', error => errors.push(error.message));
const link = name => page.getByRole('link', {name, exact:true});
const button = name => page.getByRole('button', {name, exact:true});
const row = label => page.getByRole('row').filter({hasText:label});
const roster = () => page.goto(origin + '/?controller=AgentController&action=index&plugin=Agents');
let username = 'admin.codex';

async function layouts(screen) {
    for (const [width, height] of [[1280, 800], [375, 812]]) {
        await page.setViewportSize({width, height});
        for (const colorScheme of ['light', 'dark']) {
            await page.emulateMedia({colorScheme});
            const name = [screen, width, colorScheme].join('-');
            assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), name + ' overflows');
            if (screen === 'manage') {
                const action = await row('T3 laptop').getByRole('link', {name:'Revoke'}).boundingBox();
                assert.ok(action && action.x + action.width <= width, name + ' hides token actions off-screen');
            }
            if (process.env.SHOTS) {
                const input = await page.screenshot({fullPage:true, mask:[page.locator('#mcp-token')]});
                execFileSync('convert', ['png:-', '-strip', '-quality', '76', join(process.env.SHOTS, name + '.webp')], {input});
            }
        }
    }
    await page.setViewportSize({width:1280, height:800});
}

async function issue(name, action) {
    await page.locator('#form-name').fill(name);
    const response = page.waitForResponse(r => r.request().method() === 'POST');
    await button(action).click();
    assert.equal((await response).headers()['cache-control'], 'no-store');
    await page.locator('[data-mcp-copy=bearer]').waitFor();
    const endpoint = await page.locator('#mcp-url').inputValue();
    assert.equal(new URL(endpoint).origin, origin);
    const input = page.locator('#mcp-token');
    assert.equal(await input.getAttribute('data-username'), username);
    const token = await input.inputValue();
    assert.ok(token.startsWith('kbmcp_'));
    assert.equal((await page.content()).split(token).length, 2, 'only one secret occurrence');
    await page.locator('[data-mcp-copy=bearer]').click();
    assert.ok(await page.evaluate(async () => {
        const input = document.querySelector('#mcp-token');
        return await navigator.clipboard.readText() === input.dataset.username + ':' + input.value;
    }));
    return {endpoint, token};
}

async function whoami({endpoint, token}, status = 200) {
    const response = await page.request.post(endpoint, {
        headers:{Authorization:'Bearer ' + username + ':' + token},
        data:{jsonrpc:'2.0', id:1, method:'tools/call', params:{name:'whoami', arguments:{}}},
        maxRedirects:0
    });
    assert.equal(response.status(), status);
    if (status === 200) {
        const identity = JSON.parse((await response.json()).result.content[0].text);
        assert.equal(identity.user.username, username);
        assert.equal(identity.credential.id, Number(token.split('_')[1]));
    }
}

try {
    await page.goto(origin);
    await page.locator('[name=username]').fill('admin');
    await page.locator('[name=password]').fill('admin');
    await button('Sign in').click();
    await roster();
    await page.locator('#form-kind').selectOption('codex');
    await button('Create agent').click();
    await page.getByRole('heading', {name:'Agent created', exact:true}).waitFor();
    assert.ok((await page.locator('body').innerText()).includes(username));
    assert.equal(await link('MCP tokens').count(), 1, 'New agents need a direct MCP token link');
    assert.equal(await page.getByText('Personal API token', {exact:false}).first().isVisible(), false,
        'Do not present the personal API credential as the first thing to copy');
    assert.equal(await page.getByText('MCP environment', {exact:true}).count(), 0);
    await link('MCP tokens').click();
    await page.getByRole('heading', {name:'MCP tokens for ' + username}).waitFor();
    // A token previously issued through the administrator's own profile must
    // appear under the selected agent and use that agent's bearer prefix.
    await page.goto(origin + '/?controller=TokenController&action=index&plugin=McpServer');
    const account = page.locator('[name=agent_id]');
    assert.equal(await account.inputValue(), '');
    await account.selectOption({label:username});
    const existing = await issue('From profile', 'Create token');
    await whoami(existing);
    await roster();
    await row(username).getByRole('link', {name:'MCP tokens'}).click();
    await row('From profile').waitFor();
    console.log('PASS profile Account defaults to My account, selecting admin.codex issues for admin.codex');
    assert.equal(await page.locator('#form-scope').inputValue(), 'read');
    assert.equal(await page.locator('#form-expiry').inputValue(), '30');
    console.log('PASS active agent roster link and 30-day read-only defaults');
    const original = await issue('T3 laptop', 'Create token');
    await whoami(original);
    await layouts('connect');
    const heading = page.locator('.mcp-setup .page-header h2');
    assert.ok(await heading.isVisible() && (await heading.innerText()).includes(username), 'Show the exact account on token delivery');
    await link('Back to agent tokens').click();
    assert.ok(!(await page.content()).includes(original.token));
    assert.doesNotMatch(await row('T3 laptop').innerText(), /Never/);
    await layouts('manage');
    await row('T3 laptop').getByRole('link', {name:'Rotate'}).click();
    assert.equal(await page.locator('#form-scope').inputValue(), 'read');
    const replacement = await issue('New laptop', 'Create replacement');
    assert.ok(original.token !== replacement.token);
    await whoami(replacement);
    await whoami(original);
    await link('Back to agent tokens').click();
    assert.equal(await row('New laptop').count(), 1);
    await row('T3 laptop').getByRole('link', {name:'Revoke'}).click();
    await button('Revoke token').click();
    await row('New laptop').waitFor();
    assert.equal(await row('T3 laptop').count(), 0);
    await whoami(original, 401);
    await whoami(replacement);
    await whoami(existing);
    // Reproduce the daily non-admin account with an existing manager agent.
    username = 'owner.codex';
    const admin = page;
    await roster();
    await row(username).getByRole('link', {name:'MCP tokens'}).click();
    const adminPage = admin.url();
    page = await browser.newPage();
    page.setDefaultTimeout(6500);
    await page.addInitScript(mockClipboard);
    page.on('pageerror', error => errors.push(error.message));
    await page.goto(origin);
    await page.locator('[name=username]').fill('owner');
    await page.locator('[name=password]').fill('fixture-owner');
    await button('Sign in').click();
    await roster();
    assert.equal(await link('MCP tokens').count(), 0);
    const profile = origin + '/?controller=TokenController&action=index&plugin=McpServer';
    await page.goto(profile);
    assert.equal(await page.locator('[name=agent_id]').count(), 0);
    await admin.locator('.agents-owner-access summary').click();
    await admin.getByRole('button', {name:'Allow owner to manage tokens'}).click();
    await admin.getByText('Owner access updated.', {exact:false}).waitFor();
    await page.goto(profile);
    await page.locator('[name=agent_id]').selectOption({label:username});
    const approved = await issue('Owner profile', 'Create token');
    await whoami(approved);
    await roster();
    await row(username).getByRole('link', {name:'MCP tokens'}).click();
    await row('Owner profile').waitFor();
    assert.equal(await page.locator('.agents-owner-access').count(), 0);
    await page.locator('#form-scope').selectOption('write');
    const write = await issue('Owner laptop', 'Create token');
    await whoami(write);
    const canCreate = async ({endpoint, token}) => {
        const response = await page.request.post(endpoint, {
            headers:{Authorization:'Bearer ' + username + ':' + token},
            data:{jsonrpc:'2.0', id:1, method:'tools/list', params:{}}, maxRedirects:0
        });
        return (await response.json()).result.tools.some(t => t.name === 'agent_create');
    };
    const provision = async ({endpoint, token}, kind) => {
        const response = await page.request.post(endpoint, {
            headers:{Authorization:'Bearer ' + username + ':' + token},
            data:{jsonrpc:'2.0', id:1, method:'tools/call', params:{name:'agent_create', arguments:{action:'create',kind}}},
            maxRedirects:0
        });
        assert.equal(response.status(), 200);
        const rpc = await response.json();
        assert.ok(!JSON.stringify(rpc).includes('kbmcp_'));
        if (rpc.error || rpc.result.isError) return null;
        return JSON.parse(rpc.result.content[0].text);
    };
    assert.equal(await canCreate(write), false);
    assert.equal(await provision(write, 'pi'), null);
    await link('Back to agent tokens').click();
    await row('Owner laptop').getByRole('button', {name:'Allow agent creation'}).click();
    await row('Owner laptop').getByRole('button', {name:'Stop agent creation'}).waitFor();
    assert.equal(await canCreate(write), true);
    assert.equal(await canCreate(approved), false);
    assert.equal(await provision(approved, 'pi'), null);
    assert.equal(await provision(write, 'invalid/kind'), null);
    const created = await provision(write, 'pi');
    assert.deepEqual(Object.keys(created).sort(), ['agent_user_id', 'manage_url', 'username']);
    assert.equal(created.username, 'owner.pi');
    await roster();
    await row('owner.pi').getByRole('link', {name:'MCP tokens'}).click();
    await page.getByText('No MCP tokens yet.').waitFor();
    await roster();
    await row(username).getByRole('link', {name:'MCP tokens'}).click();
    await row('Owner laptop').getByRole('button', {name:'Stop agent creation'}).click();
    await row('Owner laptop').getByRole('button', {name:'Allow agent creation'}).waitFor();
    assert.equal(await canCreate(write), false);
    assert.equal(await provision(write, 'pi'), null);
    await row('Owner laptop').getByRole('button', {name:'Allow agent creation'}).click();
    await row('Owner laptop').getByRole('button', {name:'Stop agent creation'}).waitFor();
    await admin.goto(adminPage);
    await admin.locator('.agents-owner-access summary').click();
    await admin.getByRole('button', {name:'Remove owner access'}).click();
    await admin.getByText('Owner access updated.', {exact:false}).waitFor();
    await page.goto(profile);
    const options = await page.locator('[name=agent_id] option').allTextContents();
    assert.ok(options.includes('owner.pi') && !options.includes(username));
    await roster();
    assert.equal(await row(username).getByRole('link', {name:'MCP tokens'}).count(), 0);
    assert.equal(await row('owner.pi').getByRole('link', {name:'MCP tokens'}).count(), 1);
    await whoami(write);
    assert.equal(await canCreate(write), false);
    assert.equal(await provision(write, 'pi'), null);
    console.log('PASS scoped agent creation, no credential output, withdrawal and owner access revocation');
    console.log('PASS non-admin owner, manager approval, profile and roster issuance, withdrawal, existing credentials preserved');
    assert.deepEqual(errors, []);
    console.log('PASS no-store, agent identity, last use, desktop/mobile, light/dark, rotate, revoke old 401, replacement 200');
} finally {
    await browser.close();
}
