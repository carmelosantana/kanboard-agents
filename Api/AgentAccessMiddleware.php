<?php
namespace Kanboard\Plugin\Agents\Api;

use JsonRPC\MiddlewareInterface;
use Kanboard\Core\Base;
use Kanboard\Plugin\Agents\Model\AgentAccess;
use Kanboard\Plugin\Agents\Model\AgentTable;

/**
 * Runs after core's API authentication. An agent's "All my projects" is synced before its call,
 * so it sees its owner's newest projects; after the call (at shutdown, once the procedure has run)
 * the owner gets any project the agent just made, and an owner's own new projects reach their agents.
 */
class AgentAccessMiddleware extends Base implements MiddlewareInterface
{
    /** @var callable(callable):void how work is put off until after the procedure; swapped in tests */
    public $defer = 'register_shutdown_function';

    public function execute($username, $password, $procedureName)
    {
        if (! $this->userSession->isLogged()) {
            return;
        }
        $userId = (int) $this->userSession->getId();
        $roster = new AgentTable($this->container);
        $access = new AgentAccess($this->container);

        if ($roster->isAgent($userId)) {
            $this->safely(fn () => $access->reconcileAgent($userId));
            ($this->defer)(fn () => $this->safely(function () use ($access, $userId) {
                $access->ensureOwnerOnAgentProjects($userId);
                $access->reconcileAgent($userId);
            }));
        } elseif ($roster->getByOwner($userId) !== []) {
            ($this->defer)(fn () => $this->safely(fn () => $access->reconcileOwner($userId)));
        }
    }

    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->logger->error('Agents access sync: '.$e->getMessage());
        }
    }
}
