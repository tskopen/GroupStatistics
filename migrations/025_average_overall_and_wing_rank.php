<?php
/** Migration 025: add overall wing rank and use the arithmetic mean of five scored category averages. */
return static function(PDO $db):void{
 $add=static function(string $table,string $column,string $definition)use($db):void{$cols=$db->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_COLUMN,1);if(!in_array($column,$cols,true))$db->exec('ALTER TABLE '.$table.' ADD COLUMN '.$column.' '.$definition);};
 $add('scoring_drafts','overall_wing_ranks',"TEXT NOT NULL DEFAULT '{}'");
 $add('scoring_publication_squadrons','wing_rank','INTEGER CHECK (wing_rank IS NULL OR wing_rank BETWEEN 1 AND 40)');
 // Migration 024 introduced a duplicate percentage field. Category average
 // is the single source of truth, so remove the legacy columns.
 foreach(['scoring_draft_scores','scoring_publication_scores'] as $table){
  $columns=$db->query('PRAGMA table_info('.$table.')')->fetchAll(PDO::FETCH_COLUMN,1);
  if(in_array('wing_score',$columns,true))$db->exec('ALTER TABLE '.$table.' DROP COLUMN wing_score');
 }
 $weights=[];foreach($db->query('SELECT category_key,military_weight FROM scoring_categories')->fetchAll(PDO::FETCH_ASSOC) as $row)if((float)$row['military_weight']>0)$weights[(string)$row['category_key']]=true;
 if(count($weights)!==5)throw new RuntimeException('Migration 025 requires exactly five scored categories.');
 $ids=$db->query('SELECT id FROM scoring_publications ORDER BY id ASC')->fetchAll(PDO::FETCH_COLUMN);if(!$ids)return;
 $db->beginTransaction();
 try{
  foreach(['scoringpublications','scoringpublicationscores','scoringpublicationsquadrons'] as $key){$db->exec('DROP TRIGGER IF EXISTS trg_'.$key.'_no_update');$db->exec('DROP TRIGGER IF EXISTS trg_'.$key.'_no_delete');}
  $prevCats=[];$prevSquads=[];
  $updateScore=$db->prepare('UPDATE scoring_publication_scores SET category_points=?,previous_rank=?,rank_change=?,previous_score=?,score_change=? WHERE id=?');
  $updateSquad=$db->prepare('UPDATE scoring_publication_squadrons SET opa=?,overall_rank=?,previous_opa=?,opa_change=?,previous_rank=?,rank_change=? WHERE id=?');
  foreach($ids as $idValue){
   $id=(int)$idValue;$q=$db->prepare('SELECT * FROM scoring_publication_scores WHERE publication_id=? ORDER BY category_key,squadron_id');$q->execute([$id]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
   if(!$rows)throw new RuntimeException('Publication #'.$id.' has no category rows.');
   $catRows=[];$totals=[];$currentCats=[];
   foreach($rows as $row){$key=(string)$row['category_key'];$sid=(int)$row['squadron_id'];$rank=(int)$row['category_rank'];$score=(float)$row['category_score'];
    if($sid<1||$sid>10||$rank<1||$rank>10||!is_finite($score)||$score<0||$score>100)throw new RuntimeException('Publication #'.$id.' contains invalid category data.');
    $catRows[$key][$sid]=$row;if(isset($weights[$key])){$totals[$sid]['sum']=(float)($totals[$sid]['sum']??0)+$score;$totals[$sid]['count']=(int)($totals[$sid]['count']??0)+1;}
    $currentCats[$key][$sid]=['rank'=>$rank,'score'=>$score];
   }
   foreach(array_keys($weights) as $key)if(count($catRows[$key]??[])!==10)throw new RuntimeException('Publication #'.$id.' is missing scored category '.$key.'.');
   $opa=[];for($sid=1;$sid<=10;$sid++){if((int)($totals[$sid]['count']??0)!==5)throw new RuntimeException('Publication #'.$id.' is missing averages for Squadron '.$sid.'.');$opa[]=['squadron_id'=>$sid,'opa'=>(float)$totals[$sid]['sum']/5];}
   usort($opa,static function($a,$b){$d=(float)$b['opa']-(float)$a['opa'];return abs($d)<0.0000001?((int)$a['squadron_id']<=>(int)$b['squadron_id']):($d<0?-1:1);});
   $rankMap=[];$last=null;$rank=0;foreach($opa as $i=>$row){if($last===null||abs((float)$row['opa']-(float)$last)>=0.0000001){$rank=$i+1;$last=(float)$row['opa'];}$rankMap[(int)$row['squadron_id']]=$rank;}
   foreach($rows as $row){$key=(string)$row['category_key'];$sid=(int)$row['squadron_id'];$rank=(int)$row['category_rank'];$score=(float)$row['category_score'];$prev=$prevCats[$key][$sid]??null;$updateScore->execute([11-$rank,$prev['rank']??null,$prev!==null?(int)$prev['rank']-$rank:null,$prev['score']??null,$prev!==null?$score-(float)$prev['score']:null,(int)$row['id']]);}
   $q=$db->prepare('SELECT * FROM scoring_publication_squadrons WHERE publication_id=? ORDER BY squadron_id');$q->execute([$id]);$squadRows=$q->fetchAll(PDO::FETCH_ASSOC);if(count($squadRows)!==10)throw new RuntimeException('Publication #'.$id.' must contain ten overall squadron records.');
   $currentSquads=[];foreach($squadRows as $row){$sid=(int)$row['squadron_id'];$value=(float)$totals[$sid]['sum']/5;$prev=$prevSquads[$sid]??null;$updateSquad->execute([$value,$rankMap[$sid],$prev['opa']??null,$prev!==null?$value-(float)$prev['opa']:null,$prev['rank']??null,$prev!==null?(int)$prev['rank']-(int)$rankMap[$sid]:null,(int)$row['id']]);$currentSquads[$sid]=['opa'=>$value,'rank'=>$rankMap[$sid]];}
   $prevCats=$currentCats;$prevSquads=$currentSquads;
  }
  $tables=['scoringpublications'=>'scoring_publications','scoringpublicationscores'=>'scoring_publication_scores','scoringpublicationsquadrons'=>'scoring_publication_squadrons'];
  foreach($tables as $key=>$table){$db->exec("CREATE TRIGGER IF NOT EXISTS trg_{$key}_no_update BEFORE UPDATE ON {$table} BEGIN SELECT RAISE(ABORT, 'Published scoring snapshots are immutable'); END");$db->exec("CREATE TRIGGER IF NOT EXISTS trg_{$key}_no_delete BEFORE DELETE ON {$table} BEGIN SELECT RAISE(ABORT, 'Published scoring snapshots are immutable'); END");}
  $db->commit();
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();throw $e;}
};
