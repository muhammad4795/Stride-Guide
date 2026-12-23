<?php
declare(strict_types=1);

final class Users
{
    public function __construct(private PDO $db) {}
    public function byEmail(string $email): ?array
    {
        $query = $this->db->prepare('SELECT * FROM users WHERE email = ?');
        $query->execute([$email]);
        return $query->fetch() ?: null;
    }
    public function byId(string $id): ?array
    {
        $query = $this->db->prepare('SELECT * FROM users WHERE id = ?');
        $query->execute([$id]);
        return $query->fetch() ?: null;
    }
    public function create(array $input): array
    {
        $age=$input['age']??null;
        if($age!==null)$this->requireAgeSchema();
        // Preserve registration without age while the reviewed migration is pending.
        $query = $this->db->prepare($age===null
            ? 'INSERT INTO users (email,password_hash,display_name,timezone) VALUES (?,?,?,?)'
            : 'INSERT INTO users (email,password_hash,display_name,timezone,age,age_confirmed_at) VALUES (?,?,?,?,?,NOW(6))');
        try {
            $values=[$input['email'], password_hash($input['password'], PASSWORD_DEFAULT), $input['display_name'], $input['timezone']];
            if($age!==null)$values[]=$age;
            $query->execute($values);
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) throw new ApiError(409, 'email_unavailable', 'This email cannot be registered.');
            throw $e;
        }
        return $this->byId($this->db->lastInsertId());
    }
    public static function publicData(array $user): array
    {
        return ['id' => (string)$user['id'], 'email' => $user['email'], 'display_name' => $user['display_name'], 'timezone' => $user['timezone'],
            'age'=>isset($user['age'])?(int)$user['age']:null,
            'age_confirmed_at'=>isset($user['age_confirmed_at'])?(new DateTimeImmutable($user['age_confirmed_at'],new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y-m-d\TH:i:s.uP'):null];
    }
    public function requireAgeSchema():void
    {
        try{$this->db->query('SELECT age,age_confirmed_at FROM users WHERE 1=0');}
        catch(PDOException $e){
            if(($e->errorInfo[1]??null)===1054)throw new ApiError(503,'profile_migration_pending','Age profile storage is awaiting installation.');
            throw $e;
        }
    }
    public function updateAge(string $owner,?int $age):array
    {
        return $this->updateProfile($owner,['age'=>$age]);
    }
    public function updateProfile(string $owner,array $input):array
    {
        $input=ProfileInput::patch($input);
        if(array_key_exists('age',$input))$this->requireAgeSchema();
        $sets=[];$args=[];
        if(array_key_exists('display_name',$input)){$sets[]='display_name=?';$args[]=$input['display_name'];}
        if(array_key_exists('age',$input)){
            $sets[]='age=?';$args[]=$input['age'];
            $sets[]='age_confirmed_at='.($input['age']===null?'NULL':'NOW(6)');
        }
        $args[]=$owner;
        $this->db->beginTransaction();
        try{
            $lock=$this->db->prepare('SELECT account_status FROM users WHERE id=? FOR UPDATE');$lock->execute([$owner]);
            if($lock->fetchColumn()!=='active')throw new ApiError(401,'unauthenticated','Sign in to continue.');
            $q=$this->db->prepare('UPDATE users SET '.implode(',',$sets).' WHERE id=?');$q->execute($args);
            $user=$this->byId($owner);$this->db->commit();return $user;
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
    }
}
