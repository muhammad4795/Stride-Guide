<?php
declare(strict_types=1);
require_once __DIR__.'/HeuristicRulesV04.php';

final class Direction
{
    const MODEL='flags_rf_v1', SHA='6478e6478b58f84bd0e364b8654de09ae4ba44970aa890235a086ff7709e1cfc';
    const MANIFEST='ef01001c4ecbb6217ea5d8068f199aaa6a45155f474bbf6d993094e80ebccbbe';
    const CONTRACT=['schema'=>1,'model_id'=>self::MODEL,'policy'=>HeuristicRulesV04::VERSION];
    public function __construct(private bool $enabled=false,private ?Closure $transport=null,
        private ?string $incident=null,private bool $fallback=true){
        $this->incident??=dirname(__DIR__,2).'/storage/rf-mismatch.lock';
    }
    public static function configured(array $config):self{
        return new self(($config['RF_ENABLED']??'false')==='true');
    }
    public static function request(array $payload):string
    {
        $base=dirname(__DIR__,3).'/ml/deployment/flags_rf_v1/';
        if(@hash_file('sha256',$base.'manifest.json')!==self::MANIFEST||
           @hash_file('sha256',__DIR__.'/HeuristicRulesV04.php')!=='170bc86df0ff2117ec6e78d99b3db3d9a1427156284c90e5abd8bbabdd6d4ecc')
            throw new RuntimeException('integrity');
        $key=trim((string)@file_get_contents($base.'.venv/worker.key'));
        if(!preg_match('/^[a-f0-9]{64}$/D',$key))throw new RuntimeException('credential');
        $ch=curl_init('http://127.0.0.1:8765/v1/direction');
        $raw='';
        curl_setopt_array($ch,[CURLOPT_PROXY=>'',CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT_MS=>250,
            CURLOPT_TIMEOUT_MS=>1000,CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Authorization: Bearer '.$key],
            CURLOPT_WRITEFUNCTION=>static function($ch,$chunk)use(&$raw){
                if(strlen($raw)+strlen($chunk)>1024)return 0;
                $raw.=$chunk;return strlen($chunk);
            }]);
        if(!curl_exec($ch))throw new RuntimeException(match(curl_errno($ch)){
            CURLE_OPERATION_TIMEDOUT=>'timeout',CURLE_WRITE_ERROR=>'oversize',default=>'unavailable'});
        if(curl_getinfo($ch,CURLINFO_HTTP_CODE)!==200)throw new RuntimeException('http_error');
        return $raw;
    }
    public function apply(array $policy):array
    {
        $meta=['source'=>'rules_direct','model_id'=>null,'model_sha256'=>null,'manifest_sha256'=>null,
               'schema'=>null,'check'=>'disabled','reason_code'=>null,'attempted_model_id'=>null];
        if(!$this->enabled)return $policy+['decision'=>$meta];
        $c=$policy['temporary_condition'];
        $payload=self::CONTRACT+['hours_sleep'=>$c['sleep_hours'],'stress_level'=>$c['stress_level'],
            'intensity'=>$policy['comparison']['exercise_intensity']];
        try{
            clearstatcache(true,$this->incident);
            if(is_file($this->incident))throw new RuntimeException('incident_open');
            $meta['attempted_model_id']=self::MODEL;
            $raw=($this->transport??self::request(...))($payload);
            if(!is_string($raw)||strlen($raw)>1024)throw new RuntimeException('malformed');
            $reply=json_decode($raw,true,5);
            if(!is_array($reply)||count($reply)!==4||!isset($reply['direction'])||substr_count($raw,':')!==4)
                throw new RuntimeException('malformed');
            foreach(self::CONTRACT as $k=>$v)if(($reply[$k]??null)!==$v)throw new RuntimeException('contract');
            if(!in_array($reply['direction'],['Increase','Maintain','Reduce'],true))throw new RuntimeException('invalid_class');
            if($reply['direction']!==$policy['direction']){
                error_log('RF flags_rf_v1 policy_mismatch');
                if(@file_put_contents($this->incident,"policy_mismatch\n",LOCK_EX)===false)
                    error_log('RF flags_rf_v1 incident_write_failed');
                throw new RuntimeException('policy_mismatch');
            }
            $policy['direction']=$reply['direction'];
            $meta=array_replace($meta,['source'=>'rf_flags','model_id'=>self::MODEL,'model_sha256'=>self::SHA,
                'manifest_sha256'=>self::MANIFEST,'schema'=>1,'check'=>'matched','attempted_model_id'=>null]);
        }catch(Throwable $e){
            if(!$this->fallback)throw new ApiError(503,'rf_verification_failed','Model verification failed.');
            $meta['source']='rules_fallback';
            $meta['reason_code']=in_array($e->getMessage(),['timeout','oversize','integrity','credential','http_error','malformed',
                'contract','invalid_class','policy_mismatch','incident_open'],true)?$e->getMessage():'unavailable';
            $meta['check']=$meta['reason_code']==='policy_mismatch'?'mismatch':'unavailable';
        }
        return $policy+['decision'=>$meta];
    }
}
