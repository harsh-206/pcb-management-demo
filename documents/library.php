<?php
require_once dirname(__DIR__) . '/includes/layout.php';
require_once dirname(__DIR__) . '/includes/documents.php';
require_login();
$userId=(int)current_user()['id'];
$error='';
$categories=['work_instruction'=>'Work instruction','sop'=>'SOP'];
if($_SERVER['REQUEST_METHOD']==='POST'){
    require_valid_csrf();
    $action=(string)($_POST['action']??'');
    try{
        $pdo->beginTransaction();
        if($action==='create_entry'){
            $category=(string)($_POST['category']??'');
            $title=trim((string)($_POST['title']??''));
            if(!isset($categories[$category])||$title===''||strlen($title)>200)throw new InvalidArgumentException('Choose a category and enter a title up to 200 characters.');
            $entry=$pdo->prepare('INSERT INTO document_library_entries(category,title,description,created_by) VALUES(:category,:title,:description,:user) RETURNING id');
            $entry->execute(['category'=>$category,'title'=>$title,'description'=>trim((string)($_POST['description']??''))?:null,'user'=>$userId]);
            $entryId=(int)$entry->fetchColumn();
            log_activity($pdo,$userId,'document_library_entry_created','Document Library','Created document entry '.$title.'.');
            $pdo->commit();set_flash('success','Document entry created. Upload its first revision.');redirect('documents/library.php?entry='.$entryId);
        }
        if($action!=='upload_revision')throw new InvalidArgumentException('Choose a document library action.');
        $entryId=filter_var($_POST['entry_id']??null,FILTER_VALIDATE_INT);
        if($entryId===false||$entryId===null||$entryId<1||($_FILES['document']['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)throw new InvalidArgumentException('Choose a document entry and file.');
        $entryQuery=$pdo->prepare('SELECT id,category,title FROM document_library_entries WHERE id=:id AND is_active=TRUE FOR UPDATE');
        $entryQuery->execute(['id'=>$entryId]);$entry=$entryQuery->fetch();
        if(!$entry)throw new InvalidArgumentException('Document entry not found.');
        store_private_document($pdo,$_FILES['document'],$entry['category'],(int)$entry['id'],$userId);
        log_activity($pdo,$userId,'library_document_uploaded','Document Library','Added a revision for '.$entry['title'].'.');
        $pdo->commit();set_flash('success','Document uploaded as a new revision. Earlier revisions remain available.');redirect('documents/library.php?entry='.$entryId);
    }catch(InvalidArgumentException $exception){if($pdo->inTransaction())$pdo->rollBack();$error=$exception->getMessage();}
    catch(PDOException $exception){if($pdo->inTransaction())$pdo->rollBack();$error=$exception->getCode()==='23505'?'An entry with that category and title already exists.':'The document could not be uploaded.';}
    catch(Throwable $exception){if($pdo->inTransaction())$pdo->rollBack();$error='The document could not be uploaded.';}
}
$entries=$pdo->query('SELECT e.id,e.category,e.title,e.description,e.created_at,count(d.id) AS revision_count,max(d.revision_number) AS latest_revision FROM document_library_entries e LEFT JOIN documents d ON d.entity_type=e.category AND d.entity_id=e.id WHERE e.is_active=TRUE GROUP BY e.id ORDER BY e.category,e.title')->fetchAll();
$entryId=filter_var($_GET['entry']??null,FILTER_VALIDATE_INT);$entry=null;$documents=[];
if($entryId!==false&&$entryId!==null&&$entryId>0){$query=$pdo->prepare('SELECT * FROM document_library_entries WHERE id=:id AND is_active=TRUE');$query->execute(['id'=>$entryId]);$entry=$query->fetch();if($entry){$query=$pdo->prepare('SELECT d.id,d.original_name,d.revision_number,d.mime_type,d.file_size,d.sha256,d.created_at,u.name AS uploaded_by FROM documents d JOIN users u ON u.id=d.uploaded_by WHERE d.entity_type=:category AND d.entity_id=:id ORDER BY d.revision_number DESC,d.id DESC');$query->execute(['category'=>$entry['category'],'id'=>$entryId]);$documents=$query->fetchAll();}}
render_layout_start('Document Library','document_library');
?>
<div class="page-heading"><div><h1>Work Instructions and SOPs</h1><p>Private document revisions with authenticated downloads.</p></div></div>
<?php if($error!==''): ?><div class="alert alert-danger" role="alert"><?=e($error)?></div><?php endif; ?>
<section class="panel p-4 mb-4"><h2 class="section-title mt-0">Create document entry</h2><form method="post" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="create_entry"><div class="col-md-3"><label class="form-label">Category</label><select class="form-select" name="category" required><?php foreach($categories as $key=>$label): ?><option value="<?=e($key)?>"><?=e($label)?></option><?php endforeach; ?></select></div><div class="col-md-4"><label class="form-label">Title</label><input class="form-control" name="title" maxlength="200" required></div><div class="col-md-4"><label class="form-label">Description</label><input class="form-control" name="description"></div><div class="col-md-1 d-flex align-items-end"><button class="btn btn-primary">Create</button></div></form></section>
<?php if($entry): ?><a class="btn btn-outline-secondary mb-3" href="library.php"><i class="bi bi-arrow-left me-1"></i>All document entries</a><section class="panel p-4 mb-4"><h2 class="section-title mt-0"><?=e($categories[$entry['category']])?> · <?=e($entry['title'])?></h2><p><?=e($entry['description'])?></p><form method="post" enctype="multipart/form-data" class="row g-3"><?=csrf_field()?><input type="hidden" name="action" value="upload_revision"><input type="hidden" name="entry_id" value="<?=e($entry['id'])?>"><div class="col-md-9"><label class="form-label">Document revision</label><input class="form-control" type="file" name="document" accept=".pdf,.png,.jpg,.jpeg,.webp,.csv,.txt,.docx,.xlsx" required></div><div class="col-md-3 d-flex align-items-end"><button class="btn btn-primary w-100">Upload new revision</button></div></form></section><section class="panel"><h2 class="section-title p-3 border-bottom m-0">Document revisions</h2><div class="table-wrap"><table class="table"><thead><tr><th>Revision</th><th>File</th><th>Type / size</th><th>Uploaded by</th><th>Date</th><th></th></tr></thead><tbody><?php foreach($documents as $document): ?><tr><td><?=e($document['revision_number'])?></td><td><?=e($document['original_name'])?></td><td><?=e($document['mime_type'])?> · <?=e(number_format((int)$document['file_size']/1024,1))?> KB</td><td><?=e($document['uploaded_by'])?></td><td><?=e($document['created_at'])?></td><td><a class="btn btn-sm btn-outline-secondary" href="<?=e(APP_BASE)?>/documents/download.php?id=<?=e($document['id'])?>" title="Download revision"><i class="bi bi-download"></i></a></td></tr><?php endforeach; ?><?php if($documents===[]): ?><tr><td colspan="6" class="text-secondary p-3">No revisions uploaded yet.</td><?php endif; ?></tbody></table></div></section>
<?php else: ?><section class="panel"><div class="table-wrap"><table class="table"><thead><tr><th>Category</th><th>Title</th><th>Description</th><th>Revisions</th><th>Latest revision</th><th></th></tr></thead><tbody><?php foreach($entries as $item): ?><tr><td><?=e($categories[$item['category']])?></td><td><?=e($item['title'])?></td><td><?=e($item['description'])?></td><td><?=e($item['revision_count'])?></td><td><?=e($item['latest_revision'])?></td><td><a class="btn btn-sm btn-outline-secondary" href="?entry=<?=e($item['id'])?>">Open</a></td></tr><?php endforeach; ?><?php if($entries===[]): ?><tr><td colspan="6" class="text-secondary p-3">No work instructions or SOP entries are configured.</td><?php endif; ?></tbody></table></div></section><?php endif; ?>
<?php render_layout_end(); ?>
