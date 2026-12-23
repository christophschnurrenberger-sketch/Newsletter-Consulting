<?php
declare(strict_types=1);
// Die CLI-Vorschau darf auch bei geerbten Produktivvariablen niemals mail() aufrufen.
ini_set('display_errors', '0');
$isPreview = PHP_SAPI === 'cli-server' && getenv('ACUMEN_PREVIEW') === '1'
    && in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
$json = str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json');
$interests = [
    'gespraech' => 'Erstgespräch', 'analyse' => 'Potenzialanalyse',
    'sprint' => 'Strategie- und Setup-Sprint', 'laufend' => 'Laufende Optimierung',
    'unsicher' => 'Noch unsicher',
];
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
header('X-Robots-Tag: noindex');

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function respond(int $code, string $message, array $extra = []): never {
    global $json, $isPreview;
    http_response_code($code);
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $code === 200 && !isset($extra['token']), 'message' => $message, 'preview' => $isPreview] + $extra);
    } else {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="de"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Anfrage | AcumenMail</title><link rel="stylesheet" href="assets/site.css"><main class="wrap legal"><h1>Ihre Anfrage</h1><p>'.h($message).'</p>';
        if (isset($extra['task'])) renderReview($extra);
        echo '<p><a href="index.html#contact">Zurück zum Kontakt</a> · <a href="Datenschutz.html">Datenschutz</a> · <a href="Impressum.html">Impressum</a></p></main></html>';
    }
    exit;
}

// Zweiter Schritt für Browser ohne JavaScript, auch nach korrigierbaren Fehlern.
function renderReview(array $data): void {
    global $interests, $isPreview;
    if ($isPreview) echo '<p class="notice">Lokaler Test ohne E-Mail-Versand.</p>';
    echo '<form method="post" action="kontakt.php">';
    foreach (['name'=>'Name','email'=>'E-Mail-Adresse','company'=>'Unternehmen (optional)','phone'=>'Telefon (optional)','interest'=>'Interesse (optional)','message'=>'Nachricht (20 bis 5.000 Zeichen)','captcha'=>$data['task']['question']] as $id=>$title) {
        $value = $_POST[$id] ?? '';
        if ($id === 'captcha' && ($data['task']['token'] !== ($_POST['challenge'] ?? '') || isset($data['errors']['captcha']))) $value = '';
        echo '<div class="wide"><label for="'.$id.'">'.h($title).'</label>';
        if ($id === 'interest') {
            echo '<select name="interest" id="interest">';
            foreach ($interests as $k=>$label) echo '<option value="'.$k.'"'.($value === $k ? ' selected':'').'>'.h($label).'</option>';
            echo '</select>';
        } elseif ($id === 'message') {
            echo '<textarea required rows="5" name="message" id="message">'.h($value).'</textarea>';
        } else {
            echo '<input id="'.$id.'" name="'.$id.'" value="'.h($value).'"'.(in_array($id,['company','phone'],true)?'':' required').'>';
        }
        if (isset($data['errors'][$id])) echo '<span class="error">'.h($data['errors'][$id]).'</span>';
        echo '</div>';
    }
    echo '<input type="hidden" name="challenge" value="'.h($data['task']['token']).'"><div hidden><input name="_gotcha" tabindex="-1" autocomplete="off"></div><button class="btn">Anfrage senden</button></form>';
}

function unavailable(): never {
    respond(503,'Die Anfrage konnte nicht angenommen werden. Bitte versuchen Sie es später erneut oder nutzen Sie die E-Mail-Adresse beim Kontakt.');
}

// Kurzlebige Schutzdaten eines einzelnen Webservers. Die Sperre verhindert
// konkurrierende Annahme desselben Vorgangs. Keine Formularwerte speichern.
function state(): array {
    $dir = getenv('ACUMEN_STATE_DIR') ?: ($GLOBALS['isPreview'] ? dirname(__DIR__).'/.preview' : '');
    if (!$dir || !is_dir($dir) || !realpath($dir) || !realpath($_SERVER['DOCUMENT_ROOT'])) unavailable();
    $base = str_replace('\\','/',realpath($dir)).'/';
    $root = str_replace('\\','/',realpath($_SERVER['DOCUMENT_ROOT'])).'/';
    if (str_starts_with(strtolower($base),strtolower($root))) unavailable();
    $file = fopen($base.'acumen-state.json','c+');
    if (!$file || !flock($file, LOCK_EX)) unavailable();
    $raw = stream_get_contents($file);
    $s = $raw === '' ? ['salt'=>bin2hex(random_bytes(24)), 'tokens'=>[], 'rates'=>[]] : json_decode($raw,true,32,JSON_THROW_ON_ERROR);
    $now = time();
    foreach (['rates','tokens'] as $group) {
        foreach ($s[$group] as $k=>$item) {
            if ($item['until'] <= $now) unset($s[$group][$k]);
        }
    }
    $key = hash_hmac('sha256',$_SERVER['REMOTE_ADDR'] ?? '',$s['salt']);
    $s['rates'][$key] ??= ['until'=>$now+900,'get'=>0,'post'=>0,'accepted'=>0];
    return [$file,$s,$key];
}

function saveState($file,array $s): void {
    $encoded = json_encode($s,JSON_THROW_ON_ERROR);
    if (!rewind($file) || !ftruncate($file,0) || fwrite($file,$encoded)!==strlen($encoded) || !fflush($file)) unavailable();
    fclose($file);
}

function task(array &$s): array {
    $id=bin2hex(random_bytes(24));
    $a=random_int(2,9);
    $b=random_int(1,9);
    $question="Wie viel ist $a + $b?";
    $s['tokens'][$id]=['answer'=>$a+$b,'question'=>$question,'start'=>time(),'until'=>time()+3600,'attempts'=>0,'status'=>'open'];
    return ['token'=>$id,'question'=>$question];
}

function validate(array $values): array {
    global $interests;
    $errors=[];
    if (!preg_match("/^[\\p{L}\\p{M} .’'\\x{2010}-\\x{2015}-]{1,100}$/uD",$values['name']) || !preg_match('/\p{L}/u',$values['name'])) $errors['name']='Bitte geben Sie Ihren Namen ein (bis 100 Zeichen).';
    if (strlen($values['email'])>150 || !filter_var($values['email'], FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]|%0[ad]/i',$values['email'])) $errors['email']='Bitte prüfen Sie die E-Mail-Adresse.';
    if ($values['phone']!=='' && !preg_match('/^[0-9+().\/ -]{4,40}$/D',$values['phone'])) $errors['phone']='Bitte verwenden Sie 4 bis 40 Zeichen, z. B. +49 123 4567.';
    if (!preg_match('/^[^\r\n]{0,150}$/uD',$values['company'])) $errors['company']='Bitte kürzen Sie den Firmennamen auf 150 Zeichen.';
    if (!isset($interests[$values['interest']])) $errors['interest']='Bitte wählen Sie einen Eintrag aus der Liste.';
    if (!preg_match('/^.{20,5000}$/usD',$values['message'])) $errors['message']='Bitte schreiben Sie 20 bis 5.000 Zeichen.';
    return $errors;
}

function deliver(array $v): bool {
    global $isPreview,$interests;
    $body = implode("\r\n",[
        'Anfrage über AcumenMail', 'Interesse: '.$interests[$v['interest']],
        'Name: '.$v['name'], 'E-Mail: '.$v['email'], 'Unternehmen: '.$v['company'],
        'Telefon: '.$v['phone'], '', $v['message']
    ]);
    if ($isPreview) {
        if (getenv('ACUMEN_TEST_FAILURE')==='1') return false;
        // Testtransport nimmt den Text im Arbeitsspeicher an, ohne Persistenz.
        $sink=fopen('php://memory','w+');
        if (!$sink || fwrite($sink,$body)!==strlen($body)) return false;
        rewind($sink);
        $received=stream_get_contents($sink);
        fclose($sink);
        return $received === $body;
    }
    if (PHP_SAPI==='cli-server' || getenv('ACUMEN_MAIL_ENABLED')!=='1') return false;
    $to=getenv('ACUMEN_TO');
    $from=getenv('ACUMEN_FROM');
    if (!filter_var($from,FILTER_VALIDATE_EMAIL) || !filter_var($to,FILTER_VALIDATE_EMAIL)) return false;
    $headers=['From'=>'AcumenMail <'.$from.'>', 'Reply-To'=>$v['email'],
        'Content-Type'=>'text/plain; charset=UTF-8','Content-Transfer-Encoding'=>'base64','MIME-Version'=>'1.0'];
    return @mail($to,'Neue Kontaktanfrage | AcumenMail',chunk_split(base64_encode($body)),$headers);
}

function handle(): void {
    global $json,$isPreview;
    $method=$_SERVER['REQUEST_METHOD'];
    $get=$method==='GET' && ($_GET['challenge']??'')==='1' && $json;
    if (!$get && $method!=='POST') respond(405,'Bitte nutzen Sie das Kontaktformular.');
    if (in_array($_SERVER['HTTP_SEC_FETCH_SITE']??'same-origin',['cross-site','same-site'],true)) respond(403,'Bitte öffnen Sie das Formular direkt auf der Website.');
    if (!$get) {
        if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/x-www-form-urlencoded') respond(415,'Ungültiges Anfrageformat.');
        if ((int)($_SERVER['CONTENT_LENGTH']??0)>80000) respond(413,'Anfrage zu groß.');
        $fields=['name','email','company','phone','interest','message','_gotcha','captcha','challenge'];
        foreach ($_POST as $k=>$v) {
            if (!in_array($k,$fields,true) || !is_string($v) || !preg_match('//u',$v) || str_contains($v,"\0")) respond(400,'Ungültige Eingabe.');
        }
    }
    [$file,$state,$key]=state();
    $rate=&$state['rates'][$key];
    if (($get && ++$rate['get']>60) || (!$get && ++$rate['post']>25) || count($state['tokens'])>10000 && $get) {
        saveState($file,$state);
        respond(429,'Zu viele Versuche. Bitte warten Sie 15 Minuten.');
    }
    if ($get) {
        $task=task($state);
        saveState($file,$state);
        respond(200,'Sicherheitsfrage',$task);
    }
    $v=array_map('trim',array_replace(array_fill_keys($fields,''),$_POST));
    $v['interest']=$v['interest']===''?'gespraech':$v['interest'];
    $v['message']=str_replace(["\r\n","\r"],"\n",$v['message']);
    if ($v['_gotcha']!=='') {
        saveState($file,$state);
        respond(422,'Die Sicherheitsprüfung ist fehlgeschlagen.');
    }
    $errors=validate($v);
    $id=$v['challenge'];
    if (!isset($state['tokens'][$id]) || ($state['tokens'][$id]['status']==='open' && $state['tokens'][$id]['attempts']>=8)) {
        $extra=$json ? ['renew'=>true] : ['task'=>task($state),'errors'=>$errors];
        saveState($file,$state);
        if (!$json && $id==='') respond(200,'Bitte prüfen Sie Ihre Angaben und beantworten Sie die Sicherheitsfrage.',$extra);
        respond(422,'Bitte beantworten Sie die neue Sicherheitsfrage. Ihre Angaben bleiben erhalten.',$extra);
    }
    $record=&$state['tokens'][$id];
    if ($record['status']!=='open') {
        saveState($file,$state);
        respond(409,'Diese Anfrage wurde bereits verarbeitet. Bitte prüfen Sie vor einer weiteren Anfrage den Versandstatus.',['renew'=>true]);
    }
    $record['attempts']++;
    if ((string)$record['answer']!==$v['captcha']) $errors['captcha']='Bitte prüfen Sie die Summe.';
    if (time()-$record['start']<3 && !$errors) $errors['captcha']='Bitte warten Sie drei Sekunden und senden Sie dann erneut.';
    if ($errors) {
        $extra=['errors'=>$errors];
        // Die Mindestwartezeit läuft bei einer Korrektur ohne JavaScript weiter.
        if (!$json) {
            $extra['task']=isset($record['question']) && $record['attempts']<8
                ? ['token'=>$id,'question'=>$record['question']] : task($state);
        }
        saveState($file,$state);
        respond(422,'Bitte korrigieren Sie Ihre Angaben.',$extra);
    }
    if ($rate['accepted']>=5) {
        saveState($file,$state);
        respond(429,'Bitte warten Sie 15 Minuten oder schreiben Sie eine E-Mail.');
    }
    $record['status']='pending';
    $rate['accepted']++;
    saveState($file,$state);
    $sent=deliver($v);
    [$file,$state]=state();
    if (isset($state['tokens'][$id])) $state['tokens'][$id]['status']=$sent?'accepted':'open';
    if (!$sent && isset($state['rates'][$key])) $state['rates'][$key]['accepted']=max(0,$state['rates'][$key]['accepted']-1);
    $extra=(!$json && !$sent)?['task'=>task($state)]:[];
    saveState($file,$state);
    if (!$sent) respond(503,'Die Anfrage konnte nicht gesendet werden. Bitte versuchen Sie es später erneut oder schreiben Sie eine E-Mail.',$extra);
    respond(200,$isPreview?'Testanfrage lokal angenommen. Es wurde keine E-Mail verschickt.':'Vielen Dank. Der Mailserver hat Ihre Anfrage zum Versand angenommen. Ich melde mich persönlich bei Ihnen.');
}
try { handle(); } catch (Throwable $e) { unavailable(); }
