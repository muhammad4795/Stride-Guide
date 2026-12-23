<?php
declare(strict_types=1);

final class PolarStore
{
    public function __construct(private PDO $db) {}
    private function lock(): string { return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''; }
    public function available(): bool
    {
        try { $this->db->query('SELECT user_id FROM polar_connections WHERE 1=0'); $this->db->query('SELECT id FROM polar_imports WHERE 1=0'); return true; }
        catch(PDOException) { return false; }
    }
    public function connection(string $owner,bool $lock=false): ?array
    {
        $q=$this->db->prepare('SELECT * FROM polar_connections WHERE user_id=?'.($lock?$this->lock():''));$q->execute([$owner]);return $q->fetch()?:null;
    }
    public function assertBinding(string $owner,string $polar): void
    {
        $q=$this->db->prepare('SELECT user_id,polar_user_id FROM polar_connections WHERE user_id=? OR polar_user_id=?');$q->execute([$owner,$polar]);
        foreach($q->fetchAll() as $r) if((string)$r['user_id']!==$owner||$r['polar_user_id']!==$polar)throw new ApiError(409,'polar_account_conflict','This Polar account or app account already has a different connection. Contact the project owner.');
    }
    public function connect(string $owner,string $polar,string $cipher): void
    {
        $this->db->beginTransaction();
        try {
            $old=$this->connection($owner,true); $this->assertBinding($owner,$polar);
            if($old) {$q=$this->db->prepare("UPDATE polar_connections SET token_ciphertext=?,connection_status='connected',connected_at=?,next_import_at=NULL,revision=revision+1 WHERE user_id=?");$q->execute([$cipher,date('Y-m-d H:i:s'),$owner]);}
            else {$q=$this->db->prepare("INSERT INTO polar_connections(user_id,polar_user_id,token_ciphertext,connection_status,connected_at,revision) VALUES(?,?,?,'connected',?,1)");$q->execute([$owner,$polar,$cipher,date('Y-m-d H:i:s')]);}
            $this->db->commit();
        } catch(Throwable $e) {
            if($this->db->inTransaction())$this->db->rollBack();
            if($e instanceof PDOException && in_array((string)$e->getCode(),['23000','23505'],true))throw new ApiError(409,'polar_account_conflict','Polar connection changed; reconnect after checking the account.');
            throw $e;
        }
    }
    public function disconnect(string $owner): void
    {
        $q=$this->db->prepare("UPDATE polar_connections SET token_ciphertext=NULL,connection_status='disconnected',next_import_at=NULL,revision=revision+1 WHERE user_id=?");$q->execute([$owner]);
    }
    public function reserve(string $owner): array
    {
        $this->db->beginTransaction();
        try {
            $c=$this->connection($owner,true);
            if(!$c||$c['connection_status']!=='connected')throw new ApiError(409,'polar_not_connected','Connect your own Polar account before importing.');
            if($c['next_import_at']!==null && $c['next_import_at']>date('Y-m-d H:i:s'))throw new ApiError(429,'polar_import_wait','Wait before requesting another import.');
            $q=$this->db->prepare('UPDATE polar_connections SET next_import_at=? WHERE user_id=?');$q->execute([date('Y-m-d H:i:s',time()+60),$owner]);
            $this->db->commit();return $c;
        } catch(Throwable $e) {if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function failed(string $owner,int $revision,string $code): void
    {
        if($code==='polar_reauthorize') {
            $q=$this->db->prepare("UPDATE polar_connections SET token_ciphertext=NULL,connection_status='reauthorize',revision=revision+1 WHERE user_id=? AND revision=?");$q->execute([$owner,$revision]);
        } elseif($code==='polar_rate_limited') {
            $q=$this->db->prepare('UPDATE polar_connections SET next_import_at=? WHERE user_id=? AND revision=?');$q->execute([date('Y-m-d H:i:s',time()+900),$owner,$revision]);
        }
    }
    public function persist(string $owner,array $connection,array $mapped,int $invalid): array
    {
        $this->db->beginTransaction();
        try {
            $now=$this->connection($owner,true);
            if(!$now||$now['connection_status']!=='connected'||(int)$now['revision']!==(int)$connection['revision']||$now['polar_user_id']!==$connection['polar_user_id'])throw new ApiError(409,'polar_connection_changed','Connection changed during import. Nothing was saved.');
            $result=['imported'=>0,'duplicates'=>0,'skipped_invalid'=>$invalid,'imported_with_missing_measurements'=>0];
            foreach($mapped as $r) {
                $q=$this->db->prepare('SELECT user_id FROM polar_imports WHERE polar_user_id=? AND exercise_id=?');$q->execute([$now['polar_user_id'],$r['exercise_id']]);
                $existing=$q->fetch();
                if($existing) {
                    if((string)$existing['user_id']!==$owner)throw new ApiError(409,'polar_account_conflict','Import ownership could not be verified.');
                    $result['duplicates']++;continue;
                }
                $q=$this->db->prepare("INSERT INTO workouts(user_id,source,sport_type,started_at,duration_seconds,average_heart_rate_bpm,exercise_intensity,review_status,revision,confirmed_at) VALUES(?,'polar',?,?,?,?,NULL,'pending',1,NULL)");
                $q->execute([$owner,$r['sport_type'],$r['started_at'],$r['duration_seconds'],$r['average_heart_rate_bpm']]);$id=$this->db->lastInsertId();
                $q=$this->db->prepare('INSERT INTO polar_imports(user_id,polar_user_id,exercise_id,workout_id,imported_at,mapping_version,original_sport_type,original_started_at,original_duration_seconds,original_average_heart_rate_bpm) VALUES(?,?,?,?,?,?,?,?,?,?)');
                $q->execute([$owner,$now['polar_user_id'],$r['exercise_id'],$id,date('Y-m-d H:i:s'),PolarMapper::VERSION,$r['sport_type'],$r['started_at'],$r['duration_seconds'],$r['average_heart_rate_bpm']]);
                $result['imported']++;
                if($r['started_at']===null||$r['duration_seconds']===null||$r['average_heart_rate_bpm']===null)$result['imported_with_missing_measurements']++;
            }
            $q=$this->db->prepare('UPDATE polar_connections SET last_import_at=? WHERE user_id=?');$q->execute([date('Y-m-d H:i:s'),$owner]);
            $this->db->commit();return $result;
        } catch(Throwable $e) {if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
    public function provenance(string $owner,string $workout): ?array
    {
        $q=$this->db->prepare('SELECT imported_at,mapping_version,original_sport_type,original_started_at,original_duration_seconds,original_average_heart_rate_bpm FROM polar_imports WHERE user_id=? AND workout_id=?');$q->execute([$owner,$workout]);$r=$q->fetch();
        if(!$r)return null;
        foreach(['imported_at','original_started_at'] as $key) if($r[$key]!==null)$r[$key]=(new DateTimeImmutable($r[$key]))->format('Y-m-d\TH:i:s.uP');
        foreach(['original_duration_seconds','original_average_heart_rate_bpm'] as $key)if($r[$key]!==null)$r[$key]=(float)$r[$key];
        return ['provider'=>'polar',...$r];
    }
}
