<?php
declare(strict_types=1);

// Run only in the isolated bs-docx-security-test-app container.
// This script creates synthetic fixtures and a temporary admin API token.
use BookStack\Api\ApiToken;
use BookStack\Users\Models\User;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
    echo "PASS: $message\n";
}
function need(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function body($r): string { return (string) $r->getBody(); }
function status($r): int { return $r->getStatusCode(); }
function csrf($r): string {
    need(status($r) === 200, 'Cannot obtain CSRF: HTTP ' . status($r));
    $dom = new DOMDocument();
    @$dom->loadHTML(body($r));
    $x = new DOMXPath($dom);
    $value = $x->evaluate('string((//input[@name="_token"]/@value)[1])');
    if (!$value) $value = $x->evaluate('string((//meta[@name="token" or @name="csrf-token"]/@content)[1])');
    need(is_string($value) && strlen($value) >= 20, 'CSRF token not found');
    return $value;
}
function client(): Client {
    return new Client(['base_uri'=>'http://127.0.0.1/', 'cookies'=>new CookieJar(),
        'http_errors'=>false, 'allow_redirects'=>false, 'timeout'=>60, 'connect_timeout'=>5,
        'proxy'=>'']);
}
function api(Client $c, string $token, string $method, string $path, ?array $data=null): array {
    $options = ['headers'=>['Authorization'=>'Token '.$token,'Accept'=>'application/json']];
    if ($data !== null) $options['json'] = $data;
    $r = $c->request($method, 'api/'.$path, $options);
    need(in_array(status($r), [200,201], true), "Fixture API $method $path: HTTP ".status($r).' '.substr(body($r),0,800));
    return json_decode(body($r), true, 512, JSON_THROW_ON_ERROR);
}
function login(string $email,string $password,string $path): array {
    $c = client();
    $r = $c->post('login',['form_params'=>['_token'=>csrf($c->get('login')),'email'=>$email,'password'=>$password]]);
    need(in_array(status($r),[302,303],true), 'Login HTTP '.status($r));
    $page = $c->get($path);
    need(status($page)===200 && !str_contains(body($page),'id="login-form"'), 'Authenticated page not available: HTTP '.status($page));
    return [$c, csrf($page), body($page)];
}
function postExport(Client $c,string $path,?string $token) {
    return $c->post($path.'/export/docx',[
        'headers'=>['Accept'=>'application/json','X-Requested-With'=>'XMLHttpRequest'],
        'form_params'=>$token===null?[]:['_token'=>$token]
    ]);
}
function denied($r,array $codes,string $label): void {
    $code=status($r);
    check(in_array($code,$codes,true) && !str_starts_with(body($r),"PK\x03\x04"), "$label (HTTP $code)");
}
function inspectDocx($r): array {
    need(status($r)===200, 'DOCX export HTTP '.status($r).' '.substr(body($r),0,300));
    need(str_contains(strtolower($r->getHeaderLine('Content-Disposition')),'.docx'), 'Missing DOCX download disposition');
    need(str_starts_with(body($r),"PK\x03\x04"),'Response is not a ZIP');
    $tmp=tempnam(sys_get_temp_dir(),'docx-sec-');
    need($tmp!==false,'Cannot create temporary file');
    $zip=new ZipArchive();
    try {
        file_put_contents($tmp,body($r));
        need($zip->open($tmp)===true,'Cannot open DOCX');
        $xml=$zip->getFromName('word/document.xml');
        need(is_string($xml),'DOCX document.xml missing');
        $dom=new DOMDocument(); need($dom->loadXML($xml, LIBXML_NONET),'Invalid DOCX XML');
        $xp=new DOMXPath($dom);$xp->registerNamespace('w','http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $text=''; foreach($xp->query('//w:t') as $node) $text.=$node->textContent."\n";
        $media=0;$allXml='';
        for($i=0;$i<$zip->numFiles;$i++){
            $name=$zip->getNameIndex($i);
            if(str_starts_with($name,'word/media/') && !str_ends_with($name,'/')) $media++;
            if(str_ends_with($name,'.xml') || str_ends_with($name,'.rels')) $allXml.=$zip->getFromIndex($i)."\n";
        }
        $rels=$zip->getFromName('word/_rels/document.xml.rels') ?: '';
        $zip->close();
        return ['text'=>$text,'xml'=>$allXml,'rels'=>$rels,'media'=>$media];
    } finally { @unlink($tmp); }
}
function containsMarkers(array $doc,array $markers,string $label): void {
    foreach($markers as $marker) need(str_contains($doc['text'],$marker), "$label: missing $marker");
    check(true,$label);
}
function excludesMarkers(array $doc,array $markers,string $label): void {
    foreach($markers as $marker) need(!str_contains($doc['text'],$marker) && !str_contains($doc['xml'],$marker), "$label: leaked $marker");
    check(true,$label);
}

$tokenModel=null;
try {
    need(getenv('DB_HOST')==='database' && getenv('AUTH_METHOD')==='standard' && getenv('APP_URL')==='http://127.0.0.1', 'Refusing to run outside test configuration');
    require '/app/www/vendor/autoload.php';
    $app=require '/app/www/bootstrap/app.php';
    $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
    need(config('auth.method')==='standard' && config('app.url')==='http://127.0.0.1', 'Unexpected effective app configuration');
    need(Illuminate\Support\Facades\DB::connection()->getConfig('host')==='database','Unexpected DB host');
    need(!setting('app-public'),'Test instance must not be public');
    $manifest=json_decode(file_get_contents('/app/www/themes/custom/modules/bookstack-docx-export/bookstack-module.json'),true);
    need($manifest['version']==='1.2.2','Unexpected module version');
    $admin=User::query()->where('email','admin@admin.com')->firstOrFail();
    need($admin->hasSystemRole('admin') && $admin->can('access-api'),'Default test admin lacks expected role or API access');
    $run=bin2hex(random_bytes(5)); $password=Str::random(32).'Aa1!';
    $adminPassword=Str::random(32).'Aa1!';
    $admin->forceFill(['password'=>Hash::make($adminPassword)])->save();
    $secret=Str::random(32);
    $tokenModel=(new ApiToken())->forceFill(['name'=>'DOCX security '.$run,'token_id'=>Str::random(32),'secret'=>Hash::make($secret),'user_id'=>$admin->id,'expires_at'=>now()->addDay()->toDateString()]);
    $tokenModel->save(); $token=$tokenModel->token_id.':'.$secret;
    $c=client();
    $make=fn($p,$d)=>api($c,$token,'POST',$p,$d);
    $view=['book-view-all','chapter-view-all','page-view-all'];
    $allow=$make('roles',['display_name'=>'DOCX export '.$run,'permissions'=>[...$view,'content-export']]);
    $deny=$make('roles',['display_name'=>'DOCX no export '.$run,'permissions'=>$view]);
    $readerEmail="reader-$run@example.com";$noEmail="noexport-$run@example.com";
    $reader=$make('users',['name'=>'DOCX Reader '.$run,'email'=>$readerEmail,'password'=>$password,'roles'=>[$allow['id']],'send_invite'=>false]);
    $no=$make('users',['name'=>'DOCX No Export '.$run,'email'=>$noEmail,'password'=>$password,'roles'=>[$deny['id']],'send_invite'=>false]);
    foreach([[$reader,$allow],[$no,$deny]] as [$u,$role]){
        $actual=User::query()->findOrFail($u['id']);
        need($actual->roles()->pluck('roles.id')->map(fn($id)=>(int)$id)->all()===[(int)$role['id']], 'Unexpected fixture roles');
        need(!$actual->hasSystemRole('admin') && $actual->can('content-export')===($role['id']===$allow['id']), 'Unexpected fixture permission');
    }
    $book=$make('books',['name'=>'DOCX Security '.$run]);
    $other=$make('books',['name'=>'DOCX Private Book '.$run]);
    $chapter=$make('chapters',['book_id'=>$book['id'],'name'=>'Visible Chapter '.$run]);
    $hiddenChapter=$make('chapters',['book_id'=>$book['id'],'name'=>'SECRETCHAPTER'.$run]);
    $png='iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGUlEQVR4nGO8o6HBQApgIkn1qIZRDUNKAwDJWQFMZVTPnAAAAABJRU5ErkJggg==';
    $page=$make('pages',['chapter_id'=>$chapter['id'],'name'=>'Visible Page '.$run,'html'=>'<p>VISIBLE'.$run.'</p>']);
    $hidden=$make('pages',['chapter_id'=>$chapter['id'],'name'=>'SECRETPAGETITLE'.$run,'html'=>'<p>SECRETPAGE'.$run.'</p><p><img src="data:image/png;base64,'.$png.'" alt="Private fixture image"></p>']);
    $child=$make('pages',['chapter_id'=>$hiddenChapter['id'],'name'=>'SECRETCHILDTITLE'.$run,'html'=>'<p>SECRETCHILD'.$run.'</p>']);
    $otherPage=$make('pages',['book_id'=>$other['id'],'name'=>'Private Book Page '.$run,'html'=>'<p>SECRETBOOK'.$run.'</p>']);
    $b='books/'.$book['slug'];$p=$b.'/page/'.$page['slug'];$h=$b.'/page/'.$hidden['slug'];
    $ch=$b.'/chapter/'.$chapter['slug'];$hc=$b.'/chapter/'.$hiddenChapter['slug'];
    $hp=$b.'/page/'.$child['slug'];$ob='books/'.$other['slug'];
    $hiddenLink='/link/'.$hidden['id'];
    api($c,$token,'PUT','pages/'.$page['id'],['html'=>'<p>VISIBLE'.$run.'</p><p><a href="http://127.0.0.1'.$hiddenLink.'">Restricted reference</a></p>']);
    $restrictions=['role_permissions'=>array_map(fn($id)=>['role_id'=>$id,'view'=>false,'create'=>false,'update'=>false,'delete'=>false],[$allow['id'],$deny['id']])];
    foreach(['page/'.$hidden['id'],'chapter/'.$hiddenChapter['id'],'book/'.$other['id']] as $target) api($c,$token,'PUT','content-permissions/'.$target,$restrictions);
    echo "=== Fixtures created ===\n";
    [$adminClient,$adminCsrf]=login($admin->email,$adminPassword,$p);
    [$readerClient,$readerCsrf,$readerHtml]=login($readerEmail,$password,$p);
    [$noClient,$noCsrf,$noHtml]=login($noEmail,$password,$p);
    check(str_contains($readerHtml,'data-docx-export'),'DOCX action rendered for authorized user');
    check(!str_contains($noHtml,'data-docx-export'),'DOCX action not rendered without export permission');
    foreach([$h,$hc,$hp,$ob] as $path) denied($readerClient->get($path,['headers'=>['Accept'=>'application/json']]),[403,404],"Native visibility denied: $path");
    $secretMarkers=['SECRETPAGE'.$run,'SECRETPAGETITLE'.$run,'SECRETCHAPTER'.$run,'SECRETCHILD'.$run,'SECRETCHILDTITLE'.$run];
    $control=inspectDocx(postExport($adminClient,$b,$adminCsrf));
    containsMarkers($control,['VISIBLE'.$run,...$secretMarkers],'Admin positive control contains all fixture content');
    check($control['media']>0,'Admin positive control contains embedded private-page image');
    foreach(['page'=>$p,'chapter'=>$ch,'book'=>$b] as $type=>$path){
        $doc=inspectDocx(postExport($readerClient,$path,$readerCsrf));
        containsMarkers($doc,['VISIBLE'.$run],"Authorized $type export contains visible content");
        excludesMarkers($doc,$secretMarkers,"Authorized $type export excludes restricted content");
        check($doc['media']===0,"Authorized $type export excludes private-page image");
        check(str_contains($doc['rels'],$hiddenLink) && !str_contains($doc['xml'],'w:anchor="page-'.$hidden['id'].'"'),"Restricted reference remains external in $type DOCX");
        denied(postExport($noClient,$path,$noCsrf),[403],"Export permission denied for $type");
    }
    foreach([$h,$hc,$hp,$ob] as $path) denied(postExport($readerClient,$path,$readerCsrf),[403,404],"Direct restricted export denied: $path");
    $guest=client();$guestCsrf=csrf($guest->get('login'));
    denied(postExport($guest,$p,$guestCsrf),[401,403], 'Unauthenticated export denied with valid guest CSRF');
    denied(postExport($readerClient,$p,null),[419], 'Authenticated export denied without CSRF');
    echo "=== ALL SECURITY CHECKS PASSED ===\n";
} catch(Throwable $e){
    fwrite(STDERR,"FAIL: ".$e->getMessage()."\n");
    $failed=true;
} finally { if($tokenModel && $tokenModel->exists) $tokenModel->delete(); }
exit(isset($failed)?1:0);
