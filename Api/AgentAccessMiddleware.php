<?php
namespace Kanboard\Plugin\Agents\Api;

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\MiddlewareInterface;
use Kanboard\Core\Base;
use Kanboard\Plugin\Agents\Model\AgentAccess;
use Kanboard\Plugin\Agents\Model\AgentTable;

/**
 * Runs after core's API authentication.
 *
 * An agent's "All my projects" is synced before its call; if that fails the call is refused, so an
 * agent never acts on a grant that could not be checked. After the call (at shutdown, once the
 * procedure has run) a project the agent just created is recorded and its owner made Manager, and an
 * owner's own new projects reach their agents. That after-call work is best effort and only logged.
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
            try {
                $access->reconcileAgent($userId);
                $before = in_array($procedureName, AgentAccess::CREATE_PROCEDURES, true) ? $access->lastProjectId() : null;
            } catch (\Throwable $e) {
                $this->logger->error('Agents access sync failed, refusing the call: '.$e->getMessage());
                throw new AccessDeniedException('Agent project access could not be verified');
            }
            ($this->defer)(fn () => $this->safely(function () use ($access, $userId, $before) {
                if ($before !== null) {
                    $access->recordCreated($userId, $before);
                }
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
