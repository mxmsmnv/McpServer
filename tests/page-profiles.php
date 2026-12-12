<?php namespace ProcessWire;
require dirname(__DIR__).'/vendor/autoload.php';
foreach(['Profile/ManagedPageProfile','Provider/McpProviderRegistryTrait','Security/McpClientTrait']as$file)require dirname(__DIR__).'/src/'.$file.'.php';
final class ProfileAdapterFixture implements ManagedPageProfileAdapter {
    public array $calls=[];
    public function schema():array{return ['type'=>'object','properties'=>['title'=>['type'=>'string','maxLength'=>100]],'required'=>['title'],'additionalProperties'=>false];}
    public function listPages(int $cursor,int $limit):array{return compact('cursor','limit');}
    public function getPage(int $id):array{return ['id'=>$id];}
    public function coverage():array{return [];}
    public function validate(array $package):array{return $package;}
    public function stage(array $package,string $operationId,string $clientId):array{return $this->calls[]=compact('package','operationId','clientId');}
    public function staged(string $stageId,string $clientId):array{return compact('stageId','clientId');}
    public function publish(string $stageId,string $digest,string $operationId,string $clientId):array{return compact('stageId','digest','operationId','clientId');}
    public function status(string $operationId,string $clientId):array{return compact('operationId','clientId');}
}
final class ProfileGatewayFixture {
    use McpProviderRegistryTrait; use McpClientTrait;
    public const VERSION_STRING='test';
    public ?array $activeClient=null; private ?array $toolRegistry=null;
    public array $profiles=[];
    public function namespacePrefix():string{return 'example';}
    public function serverName():string{return 'Example';}
    private function providerModules():array{return [];}
    public function wire(string $name):object{return new class($this->profiles){public function __construct(private array $p){} public function get(string $key):mixed{return $key==='mcpPageProfiles'?$this->p:null;}};}
}
$count=0;$check=static function(bool $ok,string $label)use(&$count):void{if(!$ok)throw new \RuntimeException($label);$count++;};
$gateway=new ProfileGatewayFixture();$adapter=new ProfileAdapterFixture();
$profile=new ManagedPageProfile('events',$adapter,fn()=>$gateway->requestClientContext());$gateway->profiles=[$profile];
$gateway->activeClient=['id'=>'events','scopes'=>['publish'],'allowed_tools'=>['example_pages_events_list','example_pages_events_stage']];
$tools=$gateway->tools();$check(array_column($tools,'name')===['example_pages_events_list','example_pages_events_stage'],'discovery contains only exact Events grants');
$providers=$gateway->providers();$check(count($providers)===1 && $providers[0]['module']==='profile:events' && $providers[0]['tool_count']===2,'provider discovery reflects filtered tools');
$gateway->activeClient['scopes']=['read'];$check(count($gateway->tools())===1,'exact grant cannot bypass scope');
$gateway->activeClient['allowed_tools']=[];$check($gateway->tools()===[] && $gateway->providers()===[],'empty grant hides all tools and providers');
$gateway->activeClient=['id'=>'existing-jobs-client','scopes'=>['publish'],'allowed_tools'=>null];
$check(count($gateway->tools())===2 && count($gateway->providers())===1,'legacy publish credential gains no page profile tools');
$gateway->activeClient['scopes']=['admin'];
$check(count($gateway->tools())===2,'legacy admin also needs an explicit profile grant');
$gateway->activeClient=null;$check(count($gateway->tools())===11,'local operator retains complete inventory');
$definitions=$profile->tools();
foreach($definitions as$t){$check($t['input_schema']['additionalProperties']===false,'closed tool schema');}
$stage=array_values(array_filter($definitions,fn($t)=>str_ends_with($t['name'],'_stage')))[0];
$denied=false;try{$stage['handler'](['title'=>'Draft'],'op');}catch(\RuntimeException){$denied=true;}
$check($denied && $adapter->calls===[],'profile writes cannot execute without authenticated context');
$gateway->activeClient=['id'=>'verified-client','scopes'=>['draft']];
$r=$stage['handler'](['title'=>'Draft'],'op');$check($r['clientId']==='verified-client','adapter receives trusted client identity');
$check(!array_key_exists('client_id',$stage['input_schema']['properties']),'client cannot impersonate another principal');
$validator=new \Mcp\Capability\Discovery\SchemaValidator();
$check($validator->validateAgainstJsonSchema(['package'=>['title'=>'Draft'],'operation_id'=>'op'],$stage['input_schema'])===[],'SDK validates nested package schema');
$check($validator->validateAgainstJsonSchema(['package'=>['title'=>'Draft','selector'=>'template=job'],'operation_id'=>'op'],$stage['input_schema'])!==[],'arbitrary package fields fail schema');
$list=$definitions[1];$check($validator->validateAgainstJsonSchema(['limit'=>101],$list['input_schema'])!==[],'overlarge inventory request denied');
echo 'Page profiles: '.$count." checks passed.\n";
final class CycledProfileFixture implements ManagedPageCycleProfileAdapter {
 public function schema():array{return ['type'=>'object','properties'=>['title'=>['type'=>'string']],'required'=>['title'],'additionalProperties'=>false];}
 public function listPages(int $cursor,int $limit):array{return [];}
 public function getPage(int $id):array{return [];}
 public function coverage():array{return [];}
 public function validate(array $package):array{return [];}
 public function stage(array $package,string $operationId,string $clientId):array{return [];}
 public function staged(string $stageId,string $clientId):array{return [];}
 public function publish(string $stageId,string $digest,string $operationId,string $clientId):array{return [];}
 public function status(string $operationId,string $clientId):array{return [];}
 public function cycle(string $action,string $runId,string $clientId):array{return compact('action','runId','clientId');}
 public function stageInCycle(array $package,string $operationId,string $clientId,string $runId):array{return compact('package','operationId','clientId','runId');}
 public function publishInCycle(string $stageId,string $digest,string $operationId,string $clientId,string $runId):array{return compact('stageId','digest','operationId','clientId','runId');}
}
$gateway->profiles=[new ManagedPageProfile('events',new CycledProfileFixture(),fn()=>$gateway->requestClientContext())];
$gateway->activeClient=['id'=>'events-auto','scopes'=>['publish'],'allowed_tools'=>['example_pages_events_cycle','example_pages_events_stage','example_pages_events_publish']];
$definitions=$gateway->profiles[0]->tools();$cycle=array_values(array_filter($definitions,fn($t)=>str_ends_with($t['name'],'_cycle')))[0];
$check($cycle['scope']==='draft'&&!$cycle['read_only'],'lease control is a scoped mutation');
$check($validator->validateAgainstJsonSchema(['action'=>'begin','run_id'=>'run'],$cycle['input_schema'])===[],'closed cycle schema accepts documented request');
foreach([['action'=>'eval','run_id'=>'run'],['action'=>'begin','run_id'=>'run','client_id'=>'jobs'],['action'=>'begin','run_id'=>'run','max_new'=>9999]] as $bad)$check($validator->validateAgainstJsonSchema($bad,$cycle['input_schema'])!==[],'cycle cannot impersonate or choose budget/action');
$check($cycle['handler']('begin','run')['clientId']==='events-auto','cycle identity is server-authenticated');
$stage=array_values(array_filter($definitions,fn($t)=>str_ends_with($t['name'],'_stage')))[0];$r=$stage['handler'](['title'=>'x'],'op','run');
$check($r['runId']==='run'&&$r['clientId']==='events-auto','stage receives lease context and verified principal');
$gateway->activeClient['allowed_tools']=[];$check($gateway->tools()===[],'no exact grant means no cycle tools');
$gateway->activeClient=['id'=>'old-jobs','scopes'=>['publish'],'allowed_tools'=>null];
$check(count($gateway->tools())===2,'new cycle interface grants nothing to legacy Jobs credentials');
echo 'Cycled profiles: '.$count." total checks passed.\n";
