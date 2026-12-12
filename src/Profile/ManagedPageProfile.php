<?php namespace ProcessWire;

/** Trusted installation adapter. Each implementation owns a fixed page boundary. */
interface ManagedPageProfileAdapter {
    public function schema(): array;
    public function listPages(int $cursor, int $limit): array;
    public function getPage(int $id): array;
    public function coverage(): array;
    public function validate(array $package): array;
    public function stage(array $package, string $operationId, string $clientId): array;
    public function staged(string $stageId, string $clientId): array;
    public function publish(string $stageId, string $digest, string $operationId, string $clientId): array;
    public function status(string $operationId, string $clientId): array;
}

/** Optional bounded cycle control; domain adapter owns lease and publication policy. */
interface ManagedPageCycleProfileAdapter extends ManagedPageProfileAdapter {
    public function cycle(string $action, string $runId, string $clientId): array;
    public function stageInCycle(array $package, string $operationId, string $clientId, string $runId): array;
    public function publishInCycle(string $stageId, string $digest, string $operationId, string $clientId, string $runId): array;
}

/** Closed MCP facade; contains no unrestricted ProcessWire API or selector. */
final class ManagedPageProfile {
    public function __construct(
        private string $name,
        private ManagedPageProfileAdapter $adapter,
        private \Closure $clientContext,
    ) {
        if(!preg_match('/^[a-z][a-z0-9_]{1,15}$/D', $name)) throw new \InvalidArgumentException('Invalid page profile name.');
    }

    public function name(): string { return $this->name; }

    private function clientId(): string {
        $context = ($this->clientContext)();
        if(!is_array($context) || empty($context['id'])) throw new \RuntimeException('Authenticated profile client required.');
        return (string) $context['id'];
    }

    public function tools(): array {
        $text = ['type' => 'string', 'minLength' => 1, 'maxLength' => 128, 'pattern' => '^[a-zA-Z0-9._:-]+$'];
        $digest = ['type' => 'string', 'pattern' => '^[a-f0-9]{64}$', 'minLength' => 64, 'maxLength' => 64];
        $package = $this->adapter->schema();
        if(($package['type'] ?? '') !== 'object' || ($package['additionalProperties'] ?? null) !== false) {
            throw new \RuntimeException('Page profile requires a closed package schema.');
        }
        $definitions = [
            'schema' => ['read', [], [], fn() => $package],
            'list' => ['read', ['cursor' => ['type' => 'integer', 'minimum' => 0], 'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100]], [], fn(int $cursor = 0, int $limit = 50) => $this->adapter->listPages($cursor, $limit)],
            'get' => ['read', ['id' => ['type' => 'integer', 'minimum' => 1]], ['id'], fn(int $id) => $this->adapter->getPage($id)],
            'coverage' => ['read', [], [], fn() => $this->adapter->coverage()],
            'validate' => ['read', ['package' => $package], ['package'], fn(array $package) => $this->adapter->validate($package)],
            'stage' => ['draft', ['package' => $package, 'operation_id' => $text], ['package', 'operation_id'], fn(array $package, string $operation_id) => $this->adapter->stage($package, $operation_id, $this->clientId())],
            'staged' => ['draft', ['stage_id' => $text], ['stage_id'], fn(string $stage_id) => $this->adapter->staged($stage_id, $this->clientId())],
            'publish' => ['publish', ['stage_id' => $text, 'digest' => $digest, 'operation_id' => $text], ['stage_id', 'digest', 'operation_id'], fn(string $stage_id, string $digest, string $operation_id) => $this->adapter->publish($stage_id, $digest, $operation_id, $this->clientId())],
            'status' => ['read', ['operation_id' => $text], ['operation_id'], fn(string $operation_id) => $this->adapter->status($operation_id, $this->clientId())],
        ];
        if ($this->adapter instanceof ManagedPageCycleProfileAdapter) {
            $definitions['cycle'] = ['draft', [
                'action' => ['type' => 'string', 'enum' => ['begin', 'heartbeat', 'finish', 'status']],
                'run_id' => $text,
            ], ['action', 'run_id'], fn(string $action, string $run_id) => $this->adapter->cycle($action, $run_id, $this->clientId())];
            $definitions['stage'][1]['run_id'] = $text;
            $definitions['stage'][3] = fn(array $package, string $operation_id, string $run_id = '') =>
                $this->adapter->stageInCycle($package, $operation_id, $this->clientId(), $run_id);
            $definitions['publish'][1]['run_id'] = $text;
            $definitions['publish'][3] = fn(string $stage_id, string $digest, string $operation_id, string $run_id = '') =>
                $this->adapter->publishInCycle($stage_id, $digest, $operation_id, $this->clientId(), $run_id);
        }
        $tools = [];
        foreach($definitions as $operation => [$scope, $properties, $required, $handler]) {
            $tools[] = [
                'name' => 'pages_' . $this->name . '_' . $operation,
                'title' => ucfirst($this->name) . ' ' . $operation,
                'description' => 'Governed ' . $this->name . ' page profile: ' . $operation . '.',
                'scope' => $scope, 'handler' => $handler,
                'read_only' => $scope === 'read', 'destructive' => $scope === 'publish',
                'idempotent' => true, 'open_world' => false,
                'input_schema' => ['type' => 'object', 'properties' => $properties ?: new \stdClass(), 'required' => $required, 'additionalProperties' => false],
            ];
        }
        return $tools;
    }
}
