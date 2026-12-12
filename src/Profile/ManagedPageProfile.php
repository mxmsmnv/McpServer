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
