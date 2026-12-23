<?php
declare(strict_types=1);

final class PolarConfig
{
    public static function enabled(array $c): bool { return ($c['POLAR_ENABLED']??'false')==='true'; }
    public static function ready(array $c): void
    {
        if(!self::enabled($c)) throw new ApiError(503,'polar_unavailable','Polar importing is not enabled yet.');
        if(getenv('STRIDE_PRIVATE_HTTP_LOGS')!=='1') throw new ApiError(503,'polar_private_launch_required','Use the private local launcher before connecting Polar.');
        foreach(['POLAR_CLIENT_ID','POLAR_CLIENT_SECRET','POLAR_TOKEN_KEY'] as $k) {
            if(!isset($c[$k])||$c[$k]===''||preg_match('/[\r\n]/',$c[$k])) throw new ApiError(503,'polar_configuration_required','Polar server configuration is incomplete.');
        }
        if(str_contains($c['POLAR_CLIENT_ID'],':')||strlen($c['POLAR_CLIENT_ID'])>200||strlen($c['POLAR_CLIENT_SECRET'])>500) throw new ApiError(503,'polar_configuration_required','Polar configuration is invalid.');
        new PolarVault($c['POLAR_TOKEN_KEY']);
    }
    public static function callback(array $c): string { return $c['APP_ORIGIN'].'/api/polar/callback'; }
}

final class PolarVault
{
    private string $key;
    public function __construct(string $encoded)
    {
        $key=base64_decode($encoded,true);
        if($key===false||strlen($key)!==32) throw new ApiError(503,'polar_key_invalid','Polar encryption configuration needs attention.');
        $this->key=$key;
    }
    public function seal(string $token,string $owner,string $polar): string
    {
        $nonce=random_bytes(12); $tag='';
        $cipher=openssl_encrypt($token,'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,$nonce,$tag,'stride-polar-v1|'.$owner.'|'.$polar,16);
        if($cipher===false) throw new RuntimeException('Polar encryption unavailable.');
        return 'v1:'.base64_encode($nonce.$tag.$cipher);
    }
    public function open(string $encoded,string $owner,string $polar): string
    {
        $raw=str_starts_with($encoded,'v1:')?base64_decode(substr($encoded,3),true):false;
        if($raw===false||strlen($raw)<29) throw new ApiError(503,'polar_key_invalid','Reconnect Polar after checking the encryption key.');
        $plain=openssl_decrypt(substr($raw,28),'aes-256-gcm',$this->key,OPENSSL_RAW_DATA,substr($raw,0,12),substr($raw,12,16),'stride-polar-v1|'.$owner.'|'.$polar);
        if($plain===false) throw new ApiError(503,'polar_key_invalid','Reconnect Polar after checking the encryption key.');
        return $plain;
    }
}

final class PolarConsent
{
    public static function begin(string $owner,array $config,array &$session,?int $now=null): string
    {
        $state=bin2hex(random_bytes(32));
        $session['polar_pending']=['owner'=>$owner,'state'=>$state,'at'=>$now??time()];
        return 'https://flow.polar.com/oauth2/authorization?'.http_build_query([
            'response_type'=>'code','client_id'=>$config['POLAR_CLIENT_ID'],'redirect_uri'=>PolarConfig::callback($config),
            'scope'=>'accesslink.read_all','state'=>$state], '', '&', PHP_QUERY_RFC3986);
    }
    public static function consume(string $owner,array $query,array &$session,?int $now=null): string
    {
        $pending=$session['polar_pending']??null; unset($session['polar_pending']);
        if(!$pending||$pending['owner']!==$owner||($now??time())-$pending['at']>600||!is_string($query['state']??null)||!hash_equals($pending['state'],$query['state'])) throw new ApiError(400,'polar_state_invalid','Polar connection expired or was not started in this signed-in session.');
        if(isset($query['error'])) throw new ApiError(400,'polar_consent_declined','Polar consent was declined or incomplete.');
        if(!is_string($query['code']??null)||$query['code']===''||strlen($query['code'])>2048||preg_match('/[\x00-\x20\x7f]/',$query['code'])) throw new ApiError(400,'polar_code_invalid','Polar did not provide a usable authorization code.');
        return $query['code'];
    }
}
