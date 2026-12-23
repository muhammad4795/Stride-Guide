<?php
declare(strict_types=1);

final class PolarService
{
    public function __construct(private PolarStore $store,private PolarGateway $api,private PolarVault $vault) {}
    public function status(string $owner): array
    {
        $c=$this->store->connection($owner);
        return ['available'=>true,'state'=>$c['connection_status']??'not_connected',
            'last_import_at'=>isset($c['last_import_at'])?(new DateTimeImmutable($c['last_import_at']))->format('Y-m-d\TH:i:sP'):null,
            'next_import_at'=>isset($c['next_import_at'])?(new DateTimeImmutable($c['next_import_at']))->format('Y-m-d\TH:i:sP'):null];
    }
    public function connect(string $owner,string $code): void
    {
        $identity=$this->api->exchange($code);
        $this->store->assertBinding($owner,$identity['polar_id']);
        $this->api->register($identity['token'],$identity['polar_id'],'stride-user-'.$owner);
        $cipher=$this->vault->seal($identity['token'],$owner,$identity['polar_id']);
        $this->store->connect($owner,$identity['polar_id'],$cipher);
    }
    public function import(string $owner): array
    {
        $c=$this->store->reserve($owner);
        try {
            $token=$this->vault->open($c['token_ciphertext'],$owner,$c['polar_user_id']);
            $rows=$this->api->exercises($token);$mapped=[];$invalid=0;$notRunning=0;
            foreach($rows as $row) {
                $m=PolarMapper::map($row,$c['polar_user_id']);
                if($m===null){$invalid++;continue;}
                $sport=PolarMapper::runningSport($row);
                if($sport===null){$notRunning++;continue;}
                $m['sport_type']=$sport;$mapped[]=$m;
            }
            return [...$this->store->persist($owner,$c,$mapped,$invalid),'skipped_not_running'=>$notRunning];
        } catch(ApiError $e) { $this->store->failed($owner,(int)$c['revision'],$e->errorCode);throw $e; }
    }
    public function disconnect(string $owner): void { $this->store->disconnect($owner); }
}
