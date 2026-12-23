<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/Polar/PolarMapper.php';

final class TrainingRecords
{
    public function __construct(private PDO $db,private string $owner){}

    // No import or assessment join. Each saved workout contributes at most once.
    public function runs(?string $from,string $until):array
    {
        $types=PolarMapper::RUNNING_TYPES;
        $marks=implode(',',array_fill(0,count($types),'?'));
        $sql="SELECT id,revision,source,sport_type,started_at,duration_seconds,
                     exercise_intensity,average_heart_rate_bpm,review_status
              FROM workouts WHERE user_id=? AND review_status='confirmed' AND started_at<?
              AND source IN ('manual','polar')
              AND ((source='manual' AND BINARY sport_type='running') OR BINARY sport_type IN ($marks))";
        $args=[$this->owner,$until,...$types];
        if($from===null){
            $sql.=' ORDER BY started_at DESC,id DESC LIMIT 1';
        }else{
            $sql.=' AND started_at>=? ORDER BY started_at,id';
            $args[]=$from;
        }
        $q=$this->db->prepare($sql);
        $q->execute($args);
        return $q->fetchAll();
    }

    public function directions(string $from,string $until):array
    {
        $q=$this->db->prepare("SELECT COUNT(CASE WHEN direction='Increase' THEN 1 END) AS `Increase`,
            COUNT(CASE WHEN direction='Maintain' THEN 1 END) AS `Maintain`,
            COUNT(CASE WHEN direction='Reduce' THEN 1 END) AS `Reduce`
            FROM recommendation_assessments WHERE user_id=? AND assessed_at>=? AND assessed_at<?");
        $q->execute([$this->owner,$from,$until]);
        $counts=array_map('intval',$q->fetch(PDO::FETCH_ASSOC));
        return ['total'=>array_sum($counts),'directions'=>$counts];
    }
}
