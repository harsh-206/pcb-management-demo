<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_login();
$userId=(int)current_user()['id']; $error=''; $success='';

function xlsx_column(string $ref): int { preg_match('/([A-Z]+)/',$ref,$m); $n=0; foreach(str_split($m[1]??'') as $c)$n=$n*26+ord($c)-64; return $n-1; }
function xlsx_text(SimpleXMLElement $cell, array $shared): string { $v=(string)($cell->v??''); if(isset($cell['t']) && (string)$cell['t']==='s'){ $i=(int)$v; return (string)(($shared[$i]->t??'')); } if(isset($cell['t']) && (string)$cell['t']==='inlineStr') return trim((string)$cell->is->t); return trim($v); }
function parse_xlsx(string $path): array { $z=new ZipArchive(); if($z->open($path)!==true) throw new InvalidArgumentException('Workbook could not be opened.'); $shared=[]; if(($xml=$z->getFromName('xl/sharedStrings.xml'))!==false){$s=simplexml_load_string($xml);foreach($s->si as $si){$text='';foreach($si->t as $t)$text.=(string)$t;foreach($si->r as $r)foreach($r->t as $t)$text.=(string)$t;$shared[]=(object)['t'=>$text];}} $wb=simplexml_load_string($z->getFromName('xl/workbook.xml')); $rels=simplexml_load_string($z->getFromName('xl/_rels/workbook.xml.rels')); $targets=[];foreach($rels->Relationship as $r)$targets[(string)$r['Id']]=(string)$r['Target']; $out=[];foreach($wb->sheets->sheet as $sheet){$rid=(string)$sheet->attributes('r',true)->id;$target=ltrim((string)($targets[$rid]??''),'/');if(str_starts_with($target,'xl/'))$entry=$target;else $entry='xl/'.$target;$xml=$z->getFromName($entry);if($xml===false)continue;$x=simplexml_load_string($xml);$rows=[];foreach($x->sheetData->row as $row){$a=[];foreach($row->c as $c){$idx=xlsx_column((string)$c['r']);$a[$idx]=xlsx_text($c,$shared);}if($a!==[]){$max=max(array_keys($a));for($i=0;$i<=$max;$i++)if(!array_key_exists($i,$a))$a[$i]='';ksort($a);$rows[]=$a;}}$out[(string)$sheet['name']]=$rows;} $z->close(); return $out; }

function norm(string $v): string { return strtolower(preg_replace('/[^a-z0-9]+/i','',trim($v))); }
function import_rows(array $sheets): array {
    $fields=[''=>'line_number','reference'=>'reference_value','qty'=>'qty','description'=>'description','manufacturer'=>'manufacturer','manufacturerpartnumber'=>'manufacturer_part_number','value1'=>'value1','footprint'=>'footprint','assembly'=>'assembly'];
    $out=[];
    foreach($sheets as $sheet=>$rows){
        if(!$rows) continue;
        $headers=[]; $headerRow=null;
        foreach($rows as $ri=>$row){
            $candidate=array_map('norm',$row);
            $found=array_filter($candidate,fn($h)=>in_array($h,array_keys($fields),true));
            if(count($found)>=5){$headers=$row;$headerRow=$ri;break;}
        }
        if($headers===[]) continue;
        foreach(array_slice($rows,$headerRow+1) as $row){
            $data=[];
            foreach($headers as $i=>$header){$key=$fields[norm((string)$header)]??null;if($key)$data[$key]=trim((string)($row[$i]??''));}
            if(isset($data['assembly'])) {
                $assemblyInput=strtolower(trim($data['assembly']));
                $data['assembly']=in_array($assemblyInput,['yes','no'],true)?(ucfirst($assemblyInput)):'';
                $data['assembly_correction_required']=$data['assembly']==='' && trim((string)($row[$i]??''))!=='';
                if ($data['assembly']==='' && trim((string)($data['assembly']??''))==='') {
                    $rawAssembly='';
                    foreach($headers as $headerIndex=>$header) {
                        if(norm((string)$header)==='assembly') $rawAssembly=trim((string)($row[$headerIndex]??''));
                    }
                    $data['assembly_correction_required']=$rawAssembly!=='' && !in_array(strtolower($rawAssembly),['yes','no'],true);
                }
            }
            if(array_filter($data)!==[]) $out[$sheet][]=$data;
        }
    }
    return $out;
}

if($_SERVER['REQUEST_METHOD']==='POST'){require_valid_csrf();try{
    $action=(string)($_POST['action']??'');
    $pdo->beginTransaction();
    if($action==='import_active'){
        $versionId=(int)($_POST['version_id']??0); if($versionId<1) throw new InvalidArgumentException('Select a PCB version.');
        $version=$pdo->prepare("SELECT id FROM pcb_versions WHERE id=:id AND status='active'");$version->execute(['id'=>$versionId]);if(!$version->fetchColumn())throw new InvalidArgumentException('Select an active PCB version.');
        $num=$pdo->prepare('SELECT COALESCE(MAX(revision_number),0)+1 FROM bom_revisions WHERE pcb_version_id=:version');$num->execute(['version'=>$versionId]);$revisionNumber=(int)$num->fetchColumn();
        $create=$pdo->prepare("INSERT INTO bom_revisions (pcb_version_id,revision_number,status,remarks,is_active,created_by) VALUES (:version,:revision,'active',:remarks,TRUE,:user) RETURNING id");$create->execute(['version'=>$versionId,'revision'=>$revisionNumber,'remarks'=>'Active BOM imported by Excel.','user'=>$userId]);$revisionId=(int)$create->fetchColumn();
    }else{
        $revisionId=(int)($_POST['revision_id']??0);$lock=$pdo->prepare("SELECT id FROM bom_revisions WHERE id=:id FOR UPDATE");$lock->execute(['id'=>$revisionId]);$rev=$lock->fetch();if(!$rev)throw new InvalidArgumentException('Choose a PCB version.');
    }
    $file=$_FILES['bom_file']??[];if(($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new InvalidArgumentException('Choose a BOM CSV or XLSX file.');$ext=strtolower(pathinfo((string)$file['name'],PATHINFO_EXTENSION));if(!is_uploaded_file((string)$file['tmp_name'])||!in_array($ext,['csv','xlsx']))throw new InvalidArgumentException('Only CSV and XLSX files are supported.');if($ext==='xlsx')$sheets=parse_xlsx((string)$file['tmp_name']);else{$h=fopen((string)$file['tmp_name'],'r');$rows=[];while(($r=fgetcsv($h))!==false)$rows[]=$r;fclose($h);$sheets=['Sheet1'=>$rows];}$parsed=import_rows($sheets);if(!$parsed)throw new InvalidArgumentException('No rows matching the required BOM headers were found.');$ins=$pdo->prepare('INSERT INTO bom_import_lines (bom_revision_id,source_sheet,source_row,line_number,reference_value,qty,description,manufacturer,manufacturer_part_number,value1,footprint,assembly,assembly_correction_required,raw_row,created_by) VALUES (:revision,:sheet,:row,:line,:reference,:qty,:description,:manufacturer,:mpn,:value1,:footprint,:assembly,:correction,:raw,:user)
 ON CONFLICT (bom_revision_id,source_sheet,source_row) DO UPDATE SET
 line_number=EXCLUDED.line_number,reference_value=EXCLUDED.reference_value,qty=EXCLUDED.qty,description=EXCLUDED.description,
 manufacturer=EXCLUDED.manufacturer,manufacturer_part_number=EXCLUDED.manufacturer_part_number,value1=EXCLUDED.value1,
 footprint=EXCLUDED.footprint,assembly=EXCLUDED.assembly,assembly_correction_required=EXCLUDED.assembly_correction_required,
 raw_row=EXCLUDED.raw_row,created_by=EXCLUDED.created_by,created_at=CURRENT_TIMESTAMP');$rowNum=0;foreach($sheets as $sheet=>$sheetRows){if(!isset($parsed[$sheet]))continue;foreach($parsed[$sheet] as $i=>$d){$rowNum++;$ins->execute(['revision'=>$revisionId,'sheet'=>$sheet,'row'=>$i+2,'line'=>$d['line_number']??null,'reference'=>$d['reference_value']??null,'qty'=>$d['qty']??null,'description'=>$d['description']??null,'manufacturer'=>$d['manufacturer']??null,'mpn'=>$d['manufacturer_part_number']??null,'value1'=>$d['value1']??null,'footprint'=>$d['footprint']??null,'assembly'=>$d['assembly']??null,'correction'=>($d['assembly_correction_required']??false)?1:0,'raw'=>json_encode($d),'user'=>$userId]);}}$pdo->prepare("UPDATE bom_revisions SET remarks=COALESCE(remarks,'') || CASE WHEN remarks IS NULL OR remarks='' THEN 'Imported BOM structure: #, Reference, Qty, Description, Manufacturer, Manufacturer Part Number, Value1, Footprint, Assembly.' ELSE ' Imported BOM structure.' END,updated_at=CURRENT_TIMESTAMP WHERE id=:id")->execute(['id'=>$revisionId]);$pdo->commit();$success='BOM imported: '.$rowNum.' line(s), including all recognized sheets.';}catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$error=$e instanceof InvalidArgumentException?$e->getMessage():('BOM import failed: '.$e->getMessage());}}
$revisions=$pdo->query("SELECT r.id,m.model_code,v.version_number,r.revision_number FROM bom_revisions r JOIN pcb_versions v ON v.id=r.pcb_version_id JOIN pcb_models m ON m.id=v.model_id WHERE r.status='active' AND r.is_active=TRUE ORDER BY m.model_code,v.version_number,r.revision_number DESC")->fetchAll();
$versions=$pdo->query("SELECT v.id,m.model_code,v.version_number FROM pcb_versions v JOIN pcb_models m ON m.id=v.model_id WHERE v.status='active' AND m.is_active=TRUE ORDER BY m.model_code,v.version_number")->fetchAll();
$selectedRevision=(int)($_GET['revision']??0);
render_layout_start('Import BOM','bom');
?><div class="page-heading"><div><h1>Import BOM</h1><p>Upload the original XLSX workbook. Required fields: #, Reference, Qty, Description, Manufacturer, Manufacturer Part Number, Value1, Footprint, Assembly.</p></div></div><?php if($error):?><div class="alert alert-danger"><?=e($error)?></div><?php endif;if($success):?><div class="alert alert-success"><?=e($success)?></div><?php endif;?>
<section class="panel p-4"><h2 class="section-title mt-0">Import Active BOM workbook</h2><form method="post" enctype="multipart/form-data" class="row g-3"><?=csrf_field()?>
<input type="hidden" name="action" value="import_active"><div class="col-md-5"><label class="form-label">PCB version</label><select class="form-select" name="version_id" required><option value="">Select active PCB version</option><?php foreach($versions as $r):?><option value="<?=e($r['id'])?>"><?=e($r['model_code'])?> · <?=e($r['version_number'])?></option><?php endforeach;?></select></div>
<div class="col-md-5"><label class="form-label">Original XLSX workbook</label><input class="form-control" type="file" name="bom_file" accept=".xlsx" required></div><div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100">Import</button></div></form></section><?php render_layout_end(); ?>
