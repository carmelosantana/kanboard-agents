#!/usr/bin/env bash
# KB_IMAGE=<local Kanboard Alpine image> bash Test/e2e/agent-tokens.sh /path/to/McpServer-0.6.0.zip [Agents.zip]
# Use absolute ZIP paths. Without the second ZIP, test this checkout.
# Requires the suite's testing/entrypoint-dev.sh, Docker, Node and Playwright Chromium.
# Set PLUGINS to the suite root or PLAYWRIGHT to a local module path if needed.
# Optional SHOTS points to an existing directory for masked WebP images (ImageMagick).
set -euo pipefail
cd "$(dirname "$0")/../.."
fixture=$(mktemp -d)
container=''
cleanup() {
    if [[ -n "$container" ]]; then docker rm -fv "$container" >/dev/null; fi
    rm -rf "$fixture"
}
trap cleanup EXIT
unzip -q "${1:?Pass the McpServer ZIP}" -d "$fixture"
test -f "$fixture/McpServer/Auth/TokenStore.php"
agents=$PWD
if [[ -n "${2:-}" ]]; then
    unzip -q "$2" -d "$fixture"
    agents=$fixture/Agents
    test -f "$agents/Plugin.php"
fi
container=$(docker run --pull=never -d -p 127.0.0.1::80 \
    --tmpfs /var/www/app/data:mode=0777 --tmpfs /var/www/app/plugins:mode=0777 \
    -v "$fixture/McpServer:/var/www/app/plugins/McpServer:ro" \
    -v "$agents:/var/www/app/plugins/Agents:ro" \
    -v "${PLUGINS:-$(dirname "$PWD")}/testing/entrypoint-dev.sh:/tmp/agents-entry.sh:ro" \
    --entrypoint /bin/bash "${KB_IMAGE:?Choose a local Kanboard image}" /tmp/agents-entry.sh)
address=$(docker port "$container" 80/tcp)
[[ $address == 127.0.0.1:* ]]
curl -fsS --retry 20 --retry-delay 1 --retry-connrefused --retry-all-errors "http://$address/mcp/health"
echo
docker exec -u nginx "$container" php -r '
    require "/var/www/app/app/common.php";
    $owner = $container["userModel"]->create(["username"=>"owner", "password"=>"fixture-owner", "role"=>"app-user"]);
    $agent = $container["userModel"]->create(["username"=>"owner.codex", "role"=>"app-manager"]);
    (new \Kanboard\Plugin\Agents\Model\AgentTable($container))->adopt($owner, $agent, "codex") or exit(1);
    $db = new PDO("sqlite:/var/www/app/data/db.sqlite");
    $db->exec("UPDATE users SET theme=\"auto\" WHERE id=1");
    echo json_encode($db->query("SELECT * FROM plugin_schema_versions")->fetchAll(PDO::FETCH_KEY_PAIR)), PHP_EOL;'
node Test/e2e/agent-tokens.mjs "${address##*:}"
