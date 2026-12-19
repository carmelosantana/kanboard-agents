#!/usr/bin/env bash
# KB_IMAGE=<local Kanboard image with sodium> bash Test/e2e/mcp.sh /path/to/McpServer
# Calls every Agents MCP tool over HTTP on a throwaway container, with this checkout and an unpacked
# McpServer 0.7.0 or later mounted read-only. Needs the suite's testing/entrypoint-dev.sh, Docker and Node 20+.
# Set PLUGINS to the suite root if this checkout is not directly inside it. PORT picks the loopback port,
# SUBNET (for example 10.213.90.0/24) a private network for when Docker's address pools are full.
set -euo pipefail
mcp=$(cd "${1:?Pass the McpServer directory}" && pwd)
cd "$(dirname "$0")/../.."
name=agents-mcp-e2e-$$
work=$(mktemp -d)
cleanup() {
    docker rm -fv "$name" >/dev/null 2>&1 || true
    docker volume rm "$name" >/dev/null 2>&1 || true
    docker network rm "$name" >/dev/null 2>&1 || true
    rm -rf "$work"
}
trap cleanup EXIT
free_port() {
    for port in $(seq 18200 18299); do
        (exec 3<>"/dev/tcp/127.0.0.1/$port") 2>/dev/null || { echo "$port"; return; }
    done
    echo 'No free port in 18200-18299' >&2; return 1
}
port=${PORT:-$(free_port)}
network=()
if [[ -n "${SUBNET:-}" ]]; then
    docker network create --subnet "$SUBNET" "$name" >/dev/null
    network=(--network "$name")
fi
docker run --pull=never -d --name "$name" "${network[@]}" -p "127.0.0.1:$port:80" \
    -v "$name:/var/www/app/data" --tmpfs /var/www/app/plugins:mode=0777 \
    -v "$mcp:/var/www/app/plugins/McpServer:ro" \
    -v "$PWD:/var/www/app/plugins/Agents:ro" \
    -v "${PLUGINS:-$(dirname "$PWD")}/testing/entrypoint-dev.sh:/tmp/agents-entry.sh:ro" \
    --entrypoint /bin/bash "${KB_IMAGE:?Choose a local Kanboard image}" /tmp/agents-entry.sh >/dev/null
curl -fsS --retry 30 --retry-delay 1 --retry-connrefused --retry-all-errors "http://127.0.0.1:$port/mcp/health"
echo
umask 077
docker exec -i -u nginx "$name" php >"$work/fixture.json" <<'PHP'
<?php
require '/var/www/app/app/common.php';
use Kanboard\Plugin\Agents\Model\{AgentProvisioner, AgentTable};
use Kanboard\Plugin\McpServer\Auth\TokenStore;

$container['configModel']->save(['application_url' => 'http://127.0.0.1/']);
$users = $container['userModel'];
$roster = new AgentProvisioner($container);
$tokens = new TokenStore($container['db']);
$owner = $users->create(['username' => 'owner', 'password' => 'fixture-owner']);
$other = $users->create(['username' => 'other', 'password' => 'fixture-other']);
$codex = $roster->create($owner, 'codex', issueApiToken: false)['agent_user_id'];
$claude = $roster->create($owner, 'claude', issueApiToken: false)['agent_user_id'];
$roster->create($other, 'pi', issueApiToken: false);
$issue = fn ($user, $name, $scope) => $tokens->issue($user, $name, $scope, null);
$granted = $issue($codex, 'granted', 'write');
// The owner's "Allow agent creation" click, for one credential only.
$container['db']->table('agents')->eq('agent_user_id', $codex)->update(['provision_token_id' => $granted['id']]);

$project = $container['projectModel']->create(['name' => 'Fixture'], $owner, true);
foreach ([$codex, $claude] as $agent) {
    $container['projectUserRoleModel']->addUser($project, $agent, 'project-member');
}
// Kanboard's default third column must be named as the WIP view expects.
$columns = array_flip($container['columnModel']->getList($project));
$container['columnModel']->update($columns['Work in progress'], 'In progress');
$ticket = fn ($title, $user) => $container['taskCreationModel']->create([
    'project_id' => $project, 'title' => $title, 'column_id' => $columns['Work in progress'], 'owner_id' => $user]);
$closed = $ticket('Closed, not in Done', $codex);
$container['taskStatusModel']->close($closed);
$unowned = $ticket('No owner', 0);
$private = $container['projectModel']->create(['name' => 'Other board'], $other, true);
$foreign = $container['taskCreationModel']->create(['project_id' => $private, 'title' => 'Hidden', 'owner_id' => $other]);

echo json_encode([
    'ids' => compact('owner', 'codex', 'claude', 'project', 'closed', 'unowned', 'foreign'),
    'tokens' => [
        'granted' => 'owner.codex:'.$granted['token'],
        'plain' => 'owner.codex:'.$issue($codex, 'plain', 'write')['token'],
        'read' => 'owner.codex:'.$issue($codex, 'read', 'read')['token'],
        'claude' => 'owner.claude:'.$issue($claude, 'claude', 'write')['token'],
        'owner' => 'owner:'.$issue($owner, 'owner', 'write')['token'],
        'ownerRead' => 'owner:'.$issue($owner, 'owner read', 'read')['token'],
    ],
], JSON_THROW_ON_ERROR);
PHP
node Test/e2e/mcp.mjs "$port" "$work/fixture.json"
