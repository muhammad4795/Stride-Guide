<?php
declare(strict_types=1);

interface PolarGateway
{
    public function exchange(string $code): array;
    public function register(string $token,string $polarId,string $member): void;
    public function exercises(string $token): array;
}

final class PolarClient implements PolarGateway
{
    public function __construct(private array $config,private ?Closure $transport=null) {}
    private function request(string $url,string $method,array $headers,?string $body=null): array
    {
        // Fixed endpoints only; no following provider-supplied URLs or redirects.
        if($this->transport) return ($this->transport)($url,$method,$headers,$body);
        $ch=curl_init($url); $raw='';
        curl_setopt_array($ch,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>['Accept: application/json',...$headers],
            CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_VERBOSE=>false,
            CURLOPT_WRITEFUNCTION=>static function($ch,$chunk) use (&$raw) { if(strlen($raw)+strlen($chunk)>4000000)return 0; $raw.=$chunk; return strlen($chunk); }]);
        if($body!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,$body);
        $success=curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $networkError=curl_errno($ch); curl_close($ch);
        if($success===false) throw new ApiError(502,self::networkErrorCode($networkError),'Polar could not be reached securely. Try again later.');
        if($status===204)return [$status,null];
        if($status!==200 && $status!==201)return [$status,null]; // never retain error bodies
        try { $value=json_decode($raw,true,64,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING); }
        catch(JsonException) { throw new ApiError(502,'polar_invalid_response','Polar returned an unreadable response.'); }
        return [$status,$value];
    }
    public static function networkErrorCode(int $number): string
    {
        // Fixed categories only: never expose cURL error text, request URLs or credentials.
        return match ($number) {
            5, 6 => 'polar_dns_error',
            7 => 'polar_connect_error',
            28 => 'polar_timeout',
            35, 51, 58, 59, 60, 77, 80, 82, 83, 90, 91 => 'polar_tls_error',
            default => 'polar_network_error',
        };
    }
    private static function requireStatus(int $status,array $allowed): void
    {
        if(in_array($status,$allowed,true))return;
        if($status===401)throw new ApiError(409,'polar_reauthorize','Reconnect your Polar account.');
        if($status===403)throw new ApiError(403,'polar_consent_required','Check your Polar permissions and consent.');
        if($status===429)throw new ApiError(429,'polar_rate_limited','Polar is rate limiting requests. Wait before trying again.');
        throw new ApiError(502,'polar_api_error','Polar could not complete the request. Try again later.');
    }
    public function exchange(string $code): array
    {
        [$status,$data]=$this->request('https://polarremote.com/v2/oauth2/token','POST',[
            'Authorization: Basic '.base64_encode($this->config['POLAR_CLIENT_ID'].':'.$this->config['POLAR_CLIENT_SECRET']),
            'Content-Type: application/x-www-form-urlencoded'],http_build_query(['grant_type'=>'authorization_code','code'=>$code,'redirect_uri'=>PolarConfig::callback($this->config)]));
        self::requireStatus($status,[200]);
        if(!is_array($data)||!is_string($data['access_token']??null)||!preg_match('/^[\x21-\x7E]{1,8192}$/D',$data['access_token'])||!preg_match('/^[1-9][0-9]{0,30}$/D',(string)($data['x_user_id']??''))) throw new ApiError(502,'polar_invalid_response','Polar token exchange returned incomplete information.');
        return ['token'=>$data['access_token'],'polar_id'=>(string)$data['x_user_id']];
    }
    public function register(string $token,string $polarId,string $member): void
    {
        $headers=['Authorization: Bearer '.$token,'Content-Type: application/json'];
        [$status,$data]=$this->request('https://www.polaraccesslink.com/v3/users','POST',$headers,json_encode(['member-id'=>$member],JSON_THROW_ON_ERROR));
        if($status===409) [$status,$data]=$this->request('https://www.polaraccesslink.com/v3/users/'.rawurlencode($polarId),'GET',['Authorization: Bearer '.$token]);
        self::requireStatus($status,[200]);
        if(!is_array($data)||(string)($data['polar-user-id']??'')!==$polarId)throw new ApiError(502,'polar_identity_mismatch','Polar account registration could not be verified.');
    }
    public function exercises(string $token): array
    {
        [$status,$data]=$this->request('https://www.polaraccesslink.com/v3/exercises?samples=false&zones=false&route=false','GET',['Authorization: Bearer '.$token]);
        self::requireStatus($status,[200,204]);
        if($status===204)return [];
        if(!is_array($data)||!array_is_list($data)||count($data)>2000)throw new ApiError(502,'polar_invalid_response','Polar returned an unexpected workout list.');
        return $data;
    }
}
