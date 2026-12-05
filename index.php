<?php
declare(strict_types=1);
error_reporting(E_ALL); ini_set('display_errors','0'); ini_set('log_errors','1');
/**
 * KIẾM LÃI CÙNG DENIUS v2 — single-file PHP application
 * Env: BCR_API_URL, BCR_DATA_DIR, BCR_ORDER (oldest|newest, mặc định oldest), IPQS_API_KEY (tuỳ chọn)
 */
const APP_NAME = 'Kiếm Lãi Cùng Denius 🥇';
const DEFAULT_API = 'https://bcrsexy.onrender.com/api/baccarat/';
const POLL_MS = 4000;
const CACHE_TTL = 3;
const STALE_MAX = 180;
const BANKER_BASE = 0.5069;   // Banker/(Banker+Player), 8 bộ bài, bỏ Hòa
const MIN_WARMUP = 20;
const MAX_HISTORY = 200;
const STRATS = ['FOLLOW','OPPOSE','MAJ12','BANKER','MARKOV1','MARKOV2','PATTERN','REGIME','DERIVED'];
const STRAT_LABEL = ['FOLLOW'=>'Theo ván trước','OPPOSE'=>'Đảo ván trước','MAJ12'=>'Đa số 12 ván','BANKER'=>'Cố định Cái','MARKOV1'=>'Markov bậc 1','MARKOV2'=>'Markov bậc 2','PATTERN'=>'Khớp mẫu cầu','REGIME'=>'Theo trạng thái','DERIVED'=>'Cầu phụ (Big Eye/Small/Cockroach)'];

$storeDir = getenv('BCR_DATA_DIR') ?: (sys_get_temp_dir() . '/denius-bcr-data');
if (!is_dir($storeDir)) { @mkdir($storeDir, 0700, true); }
$storeFile = $storeDir . '/state.json';

session_name('denius_bcr_session');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),'httponly'=>true,'samesite'=>'Lax']);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
$csrf = $_SESSION['csrf'];
session_write_close(); // nhả khóa session: các request song song không bị xếp hàng

function jsonOut(array $data, int $status=200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE|JSON_PARTIAL_OUTPUT_ON_ERROR); exit;
}
function newDevice(): array { return ['day'=>'','used'=>0,'session'=>null,'history'=>[],'totals'=>['wins'=>0,'hands'=>0]]; }
function mutateStore(string $file, callable $fn) {
    $fp = fopen($file, 'c+'); if (!$fp) throw new RuntimeException('Không mở được kho dữ liệu');
    if (!flock($fp, LOCK_EX)) { fclose($fp); throw new RuntimeException('Không khóa được kho dữ liệu'); }
    try {
        $db = json_decode((string)stream_get_contents($fp), true);
        if (!is_array($db) || !isset($db['devices']) || !is_array($db['devices'])) $db = ['devices'=>[]];
        $res = $fn($db);
        ftruncate($fp, 0); rewind($fp);
        fwrite($fp, json_encode($db, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)); fflush($fp);
        return $res;
    } finally { flock($fp, LOCK_UN); fclose($fp); }
}
function deviceId(): string {
    $id = (string)($_SERVER['HTTP_X_DENIUS_DEVICE'] ?? '');
    if (!preg_match('/^[a-f0-9-]{24,64}$/i', $id)) return '';
    return hash('sha256', $id);
}
function clientIp(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'); }
function vpnStatus(): array {
    $key = getenv('IPQS_API_KEY') ?: '';
    if ($key === '') return ['checked'=>false,'blocked'=>false,'message'=>'Kiểm tra VPN chưa được cấu hình'];
    $ip = clientIp();
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return ['checked'=>false,'blocked'=>false,'message'=>'Không xác định được IP'];
    $url = 'https://ipqualityscore.com/api/json/ip/' . rawurlencode($key) . '/' . rawurlencode($ip) . '?strictness=1&allow_public_access_points=true';
    $ch = curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>3,CURLOPT_TIMEOUT=>5]);
    $raw = curl_exec($ch); $code = (int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    $j = json_decode((string)$raw,true);
    if ($code !== 200 || !is_array($j) || empty($j['success'])) return ['checked'=>false,'blocked'=>false,'message'=>'Dịch vụ kiểm tra IP tạm thời không khả dụng'];
    $bad = !empty($j['vpn']) || !empty($j['proxy']) || !empty($j['tor']) || !empty($j['active_vpn']);
    return ['checked'=>true,'blocked'=>$bad,'message'=>$bad?'Phát hiện VPN/proxy/Tor':'IP không bị đánh dấu VPN/proxy'];
}

/* ---------- API: tải, chuẩn hoá, đệm ---------- */
function apiUrl(): string { return getenv('BCR_API_URL') ?: DEFAULT_API; }
function httpGet(string $url): string {
    if (!filter_var($url,FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['http','https'],true)) throw new RuntimeException('BCR_API_URL không hợp lệ');
    $last = '';
    for ($try=0; $try<2; $try++) { // thử lại 1 lần: service Render free hay ngủ đông
        $ch = curl_init($url);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>4,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>30,CURLOPT_ENCODING=>'',CURLOPT_HTTPHEADER=>['Accept: application/json, text/plain, */*','Cache-Control: no-cache'],CURLOPT_USERAGENT=>'Mozilla/5.0 (compatible; DeniusBCR/2.0)']);
        $raw = curl_exec($ch); $err = curl_error($ch); $code = (int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
        if ($raw !== false && $code >= 200 && $code < 300) return (string)$raw;
        $last = $err ?: ('HTTP '.$code);
        if ($try === 0) usleep(600000);
    }
    throw new RuntimeException('API không phản hồi: '.$last);
}
function normalizeResult($v): string {
    if (is_array($v)) $v = $v['result'] ?? $v['ket_qua'] ?? $v['winner'] ?? $v['name'] ?? '';
    $s = mb_strtolower(trim((string)$v),'UTF-8');
    if (preg_match('/^(b|banker|bank|cái|cai|庄|庄家)/u',$s)) return 'B';
    if (preg_match('/^(p|player|play|con|闲|闲家)/u',$s)) return 'P';
    if (preg_match('/^(t|tie|draw|hoa|hòa|和)/u',$s)) return 'T';
    return '';
}
function extractSeq($v): array {
    if (is_array($v)) { $out=[]; foreach($v as $x){$r=normalizeResult($x);if($r!=='')$out[]=$r;} return $out; }
    $s=(string)$v; $out=[];
    if (preg_match_all('/Banker|Player|Tie|Bank|Play|Hòa|Hoa|庄|闲|和|B|P|T/iu',$s,$m)) foreach($m[0] as $x){$r=normalizeResult($x);if($r!=='')$out[]=$r;}
    return $out;
}
function normalizeTables(array $j): array {
    $rows=$j;
    foreach(['data','tables','result','results','items','list','bans','response'] as $k) if(isset($j[$k]) && is_array($j[$k])) {$rows=$j[$k];break;}
    if (isset($rows['data']) && is_array($rows['data'])) $rows=$rows['data'];
    $out=[];
    foreach($rows as $key=>$o){
        if (is_string($o)) $o=['result'=>$o,'id'=>(string)$key];
        if (!is_array($o)) continue;
        $id=$o['ban']??$o['table']??$o['tableId']??$o['table_id']??$o['tableName']??$o['id']??$o['name']??(is_string($key)?$key:null);
        if ($id===null) continue;
        $seq=extractSeq($o['history']??$o['results']??$o['result']??$o['ket_qua']??$o['kq']??$o['road']??$o['cau']??$o['shoe']??[]);
        $id=(string)$id;
        if (!isset($out[$id]) || count($seq)>count($out[$id]['seq'])) $out[$id]=['id'=>$id,'seq'=>$seq,'updated'=>$o['time']??$o['updatedAt']??$o['timestamp']??null];
    }
    return array_values($out);
}
function fetchApi(): array {
    $j = json_decode(httpGet(apiUrl()), true);
    if (!is_array($j)) throw new RuntimeException('API trả về dữ liệu không phải JSON');
    $t = normalizeTables($j);
    if (!$t) throw new RuntimeException('API không có dữ liệu bàn (kiểm tra bằng nút Chẩn đoán API)');
    if (getenv('BCR_ORDER') === 'newest') foreach ($t as &$x) $x['seq'] = array_reverse($x['seq']);
    unset($x);
    return $t;
}
function fetchTables(): array {
    global $storeDir; clearstatcache();
    $f = $storeDir.'/api_cache.json';
    $read = function() use ($f) { $c = json_decode((string)@file_get_contents($f), true); return is_array($c) ? $c : null; };
    if (is_file($f) && time()-filemtime($f) < CACHE_TTL && ($c=$read())) return ['tables'=>$c,'stale'=>false,'age'=>time()-filemtime($f)];
    try {
        $t = fetchApi(); @file_put_contents($f, json_encode($t, JSON_UNESCAPED_UNICODE), LOCK_EX);
        return ['tables'=>$t,'stale'=>false,'age'=>0];
    } catch (Throwable $e) {
        if (is_file($f) && time()-filemtime($f) < STALE_MAX && ($c=$read())) return ['tables'=>$c,'stale'=>true,'age'=>time()-filemtime($f),'warn'=>$e->getMessage()];
        throw $e;
    }
}

/* ---------- Engine phân tích ---------- */
function bpOnly(array $s): array { return array_values(array_filter($s,fn($x)=>$x==='B'||$x==='P')); }
function opp(string $x): string { return $x==='B'?'P':'B'; }
function runsOf(array $s): array {
    $r=[]; foreach($s as $x){if($x==='T')continue;$n=count($r);if($n && $r[$n-1]['v']===$x)$r[$n-1]['n']++;else $r[]=['v'=>$x,'n'=>1];}return $r;
}
function flipRate(array $s): float {
    $n=count($s); if($n<2) return 0.0; $f=0; for($i=1;$i<$n;$i++) if($s[$i]!==$s[$i-1]) $f++; return $f/($n-1);
}
function entropyOf(array $s): float {
    $s=bpOnly($s);$n=count($s);if(!$n)return 1.0;
    $b=count(array_filter($s,fn($x)=>$x==='B'))/$n;$p=1-$b;$h=0;
    foreach([$b,$p] as $v) if($v>0)$h-=$v*log($v,2); return $h;
}
/** Cầu phụ: k=1 Big Eye Boy, k=2 Small Road, k=3 Cockroach Pig. R = lặp/đều, B = lệch. Hòa bị bỏ qua. */
function derive(array $q): array {
    $cols=[];$last='';$d=[1=>[],2=>[],3=>[]];
    foreach($q as $x){
        if($x!==$last){$cols[]=1;$last=$x;$r=1;} else {$cols[count($cols)-1]++;$r=$cols[count($cols)-1];}
        $c=count($cols);
        foreach([1,2,3] as $k){
            if($r===1){ if($c>=$k+2) $d[$k][]=($cols[$c-2]===$cols[$c-2-$k])?'R':'B'; }
            elseif($c>=$k+1){ $L=$cols[$c-1-$k]; $d[$k][]=($L>=$r||$L<$r-1)?'R':'B'; }
        }
    }
    return $d;
}
function deriveProject(array $q): array {
    $out=['B'=>0,'P'=>0]; if(!$q) return $out; $base=derive($q);
    foreach(['B','P'] as $side){
        $d=derive(array_merge($q,[$side]));
        foreach([1,2,3] as $k) if(count($d[$k])>count($base[$k]) && end($d[$k])==='R') $out[$side]++;
    }
    return $out;
}
function regimeOf(array $q): string {
    $n=count($q); if($n<12) return 'MIXED';
    $runs=runsOf($q);$rn=count($runs);$tail=$runs[$rn-1]['n'];$prev=$rn>1?$runs[$rn-2]['n']:0;
    $flip8=flipRate(array_slice($q,-8))*7;
    $r12=array_slice($q,-12);$b12=count(array_filter($r12,fn($x)=>$x==='B'));$skew=abs($b12-(12-$b12));
    $fa=flipRate(array_slice($q,-6));$fb=flipRate(array_slice($q,-12,6));
    $lens=array_column(array_slice($runs,-8),'n');$mean=array_sum($lens)/count($lens);$var=0;foreach($lens as $l)$var+=($l-$mean)**2;$sd=sqrt($var/count($lens));
    if($tail>=4) return 'STREAK';
    if($prev>=4 && $tail<=2) return 'REVERSAL';
    if($flip8>=6) return 'ALTERNATING';
    if(abs($fa-$fb)>=0.4) return 'TRANSITION';
    if($skew>=4) return 'TREND';
    if($sd>=1.6) return 'CHAOTIC';
    if($skew<=2 && $sd<1.0) return 'STABLE';
    return 'MIXED';
}
function markov(array $q,int $order): ?string {
    $n=count($q); if($n<$order+10) return null;
    $ctx=implode('',array_slice($q,-$order)); $cnt=['B'=>0,'P'=>0];
    for($i=$order;$i<$n;$i++) if(implode('',array_slice($q,$i-$order,$order))===$ctx) $cnt[$q[$i]]++;
    if($cnt['B']+$cnt['P']<6 || $cnt['B']===$cnt['P']) return null;
    return $cnt['B']>$cnt['P']?'B':'P';
}
function patternNext(array $q): ?string {
    $n=count($q);
    foreach([5,4,3] as $L){
        if($n<$L+8) continue; $ctx=array_slice($q,-$L); $cnt=['B'=>0,'P'=>0];
        for($i=$L;$i<$n;$i++) if(array_slice($q,$i-$L,$L)===$ctx) $cnt[$q[$i]]++;
        if($cnt['B']+$cnt['P']>=4 && $cnt['B']!==$cnt['P']) return $cnt['B']>$cnt['P']?'B':'P';
    }
    return null;
}
function stratPick(string $name,array $q,string $regime): ?string {
    $n=count($q); if($n<4) return null; $last=$q[$n-1];
    return match($name){
        'FOLLOW'=>$last,
        'OPPOSE'=>opp($last),
        'MAJ12'=>(function() use($q){$w=array_slice($q,-12);$b=count(array_filter($w,fn($x)=>$x==='B'));$p=count($w)-$b;return $b===$p?null:($b>$p?'B':'P');})(),
        'BANKER'=>'B',
        'MARKOV1'=>markov($q,1),
        'MARKOV2'=>markov($q,2),
        'PATTERN'=>patternNext($q),
        'REGIME'=>match($regime){'STREAK'=>$last,'ALTERNATING'=>opp($last),'TREND'=>stratPick('MAJ12',$q,$regime),default=>null},
        'DERIVED'=>(function() use($q){$d=deriveProject($q);return $d['B']===$d['P']?null:($d['B']>$d['P']?'B':'P');})(),
        default=>null,
    };
}
function wilsonLower(int $h,int $n,float $z=1.645): float {
    if($n<=0) return 0.0; $p=$h/$n; $d=1+$z*$z/$n; $c=$p+$z*$z/(2*$n); $m=$z*sqrt(($p*(1-$p)+$z*$z/(4*$n))/$n); return ($c-$m)/$d;
}
/** Walk-forward trên toàn bộ lịch sử mọi bàn: mỗi ván chỉ dùng dữ liệu TRƯỚC nó. Tính theo từng trạng thái. Đệm 45s. */
function pooledValidation(array $tables): array {
    global $storeDir; clearstatcache();
    $f=$storeDir.'/engine_cache.json';
    if(is_file($f) && time()-filemtime($f)<45){ $c=json_decode((string)@file_get_contents($f),true); if(is_array($c)) return $c; }
    $stat=[];
    foreach($tables as $t){
        $q=array_slice(bpOnly($t['seq']),-120);$n=count($q);
        for($i=MIN_WARMUP;$i<$n;$i++){
            $hist=array_slice($q,0,$i);$actual=$q[$i];$rg=regimeOf($hist);
            foreach(STRATS as $s){
                $p=stratPick($s,$hist,$rg); if($p===null) continue; $h=($p===$actual)?1:0;
                foreach([$rg,'ALL'] as $key){ $stat[$key][$s]??=[0,0]; $stat[$key][$s][0]+=$h; $stat[$key][$s][1]++; }
            }
        }
    }
    $val=[];
    foreach($stat as $key=>$by) foreach($by as $s=>[$h,$n]){
        $acc=$h/$n; $se=sqrt(BANKER_BASE*(1-BANKER_BASE)/$n);
        $val[$key][$s]=['h'=>$h,'n'=>$n,'acc'=>$acc,'lb'=>wilsonLower($h,$n),'z'=>($acc-BANKER_BASE)/$se];
    }
    @file_put_contents($f,json_encode($val),LOCK_EX);
    return $val;
}
function leaderboard(array $val): array {
    $rows=[]; foreach(($val['ALL']??[]) as $s=>$e) $rows[]=['s'=>$s,'label'=>STRAT_LABEL[$s]??$s,'acc'=>round($e['acc']*100,2),'n'=>$e['n'],'z'=>round($e['z'],2),'lb'=>round($e['lb']*100,2)];
    usort($rows,fn($a,$b)=>$b['lb']<=>$a['lb']);
    return ['baseline'=>round(BANKER_BASE*100,2),'rows'=>$rows];
}
function decide(array $seq,array $val): array {
    $q=bpOnly($seq);$n=count($q);
    if($n<MIN_WARMUP) return ['pick'=>'WAIT','reason'=>'Chưa đủ '.MIN_WARMUP.' kết quả Cái/Con để phân tích ('.$n.').','confidence'=>0,'meta'=>null];
    $rg=regimeOf($q);$byRg=$val[$rg]??[];$all=$val['ALL']??[];$cands=[];
    foreach(STRATS as $s){
        $e=$byRg[$s]??null;$src='regime'; if(!$e||$e['n']<40){$e=$all[$s]??null;$src='all';}
        if(!$e||$e['n']<40) continue; $cands[]=['s'=>$s,'src'=>$src]+$e;
    }
    usort($cands,fn($a,$b)=>$b['lb']<=>$a['lb']);
    foreach($cands as $c){
        $p=stratPick($c['s'],$q,$rg); if($p===null) continue;
        $sig=$c['z']>=2.54 && $c['acc']>BANKER_BASE; // Bonferroni cho 9 chiến thuật
        $meta=['regime'=>$rg,'strategy'=>$c['s'],'label'=>STRAT_LABEL[$c['s']],'acc'=>round($c['acc']*100,1),'n'=>$c['n'],'lb'=>round($c['lb']*100,1),'z'=>round($c['z'],2),'src'=>$c['src'],'significant'=>$sig,'baseline'=>round(BANKER_BASE*100,1)];
        return ['pick'=>$p,'reason'=>STRAT_LABEL[$c['s']].' · kiểm chứng '.$meta['acc'].'% / '.$c['n'].' ván'.($sig?' · vượt mốc cơ sở':' · chưa khác ngẫu nhiên'),'confidence'=>$meta['acc'],'meta'=>$meta];
    }
    $meta=['regime'=>$rg,'strategy'=>'BANKER','label'=>STRAT_LABEL['BANKER'],'acc'=>round(BANKER_BASE*100,1),'n'=>0,'lb'=>0,'z'=>0,'src'=>'base','significant'=>false,'baseline'=>round(BANKER_BASE*100,1)];
    return ['pick'=>'B','reason'=>'Mốc cơ sở: Cái xuất hiện nhiều hơn Con (~50,7% khi bỏ Hòa). Chưa đủ dữ liệu kiểm chứng.','confidence'=>$meta['acc'],'meta'=>$meta];
}
function analyzeTable(array $s): array {
    $q=bpOnly($s);$n=count($q);
    if($n<12) return ['score'=>0,'label'=>'Thiếu dữ liệu','detail'=>'Cần tối thiểu 12 kết quả Cái/Con','usable'=>false,'regime'=>'MIXED'];
    $last=array_slice($q,-20);$recent=array_slice($q,-8);$runs=runsOf($q);$tail=$runs[count($runs)-1];
    $chop=flipRate($recent);$b20=count(array_filter($last,fn($x)=>$x==='B'))/count($last);$b8=count(array_filter($recent,fn($x)=>$x==='B'))/count($recent);
    $runLens=array_column(array_slice($runs,-8),'n');$avg=$runLens?array_sum($runLens)/count($runLens):1;
    $w=array_slice($s,-20);$tieRatio=count(array_filter($w,fn($x)=>$x==='T'))/max(1,count($w));
    $stability=max(0,1-abs($chop-.5)*2);$sample=min(1,$n/60);
    $quality=(0.28*$sample+0.22*$stability+0.18*(1-min(1,$tieRatio*3))+0.17*(1-min(1,abs($b8-$b20)*2))+0.15*(1-min(1,abs($tail['n']-$avg)/4)))*100;
    $label=$quality>=72?'Dữ liệu ổn định':($quality>=55?'Có thể theo dõi':'Nhiễu / biến động');
    $shape=$tail['n']>=3?'Bệt '.($tail['v']==='B'?'Cái':'Con').' '.$tail['n']:($chop>=.72?'Luân phiên mạnh':'Hỗn hợp');
    return ['score'=>round($quality,1),'label'=>$label,'detail'=>$shape.' · '.$n.' kết quả · hòa '.round($tieRatio*100,1).'%','usable'=>$n>=MIN_WARMUP && $quality>=48,'regime'=>regimeOf($q)];
}
function bestTable(array $tables): ?array {
    $best=null;$bs=-1.0; foreach($tables as $t){$a=analyzeTable($t['seq']); if($a['usable'] && $a['score']>$bs){$bs=$a['score'];$best=$t;}} return $best;
}
function tableView(array $seq): array {
    $q=bpOnly($seq);$n=count($q);$runs=runsOf($q);$lens=array_column($runs,'n');
    $b=count(array_filter($q,fn($x)=>$x==='B'));$tr=['BB'=>0,'BP'=>0,'PB'=>0,'PP'=>0];
    for($i=1;$i<$n;$i++) $tr[$q[$i-1].$q[$i]]++;
    $d=derive($q);
    return ['seq'=>array_slice($seq,-30),'n'=>$n,'b'=>$b,'p'=>$n-$b,'t'=>count($seq)-$n,'longest'=>$lens?max($lens):0,'avg_run'=>$lens?round(array_sum($lens)/count($lens),2):0,'trans'=>$tr,'regime'=>regimeOf($q),'derived'=>['r1'=>array_slice($d[1],-20),'r2'=>array_slice($d[2],-20),'r3'=>array_slice($d[3],-20)],'proj'=>deriveProject($q)];
}

/* ---------- Phiên theo dõi: đồng bộ, tự chấm ---------- */
function syncNew(array $base,array $seq): ?array {
    $nb=count($base);$ns=count($seq); if($nb===0) return $seq;
    if($ns>=$nb && array_slice($seq,0,$nb)===$base) return array_slice($seq,$nb);       // lịch sử dài thêm
    $minOverlap=min($nb,8);
    for($shift=1;$shift<=min(40,$nb-$minOverlap);$shift++){                              // cửa sổ trượt: API chỉ giữ N ván gần nhất
        $ov=$nb-$shift; if($ov>$ns) continue;
        if(array_slice($base,$shift)===array_slice($seq,0,$ov)) return array_slice($seq,$ov);
    }
    return null;                                                                          // không khớp: bàn sang ván bài mới / API làm mới
}
function setPending(array &$s,array $seq,array $val): void {
    if(!empty($s['pending'])) return; $d=decide($seq,$val);
    if($d['pick']==='WAIT'){ $s['pending']=null; $s['wait']=$d['reason']; return; }
    $s['wait']=''; $s['pending']=['pick'=>$d['pick'],'reason'=>$d['reason'],'confidence'=>$d['confidence'],'meta'=>$d['meta'],'at'=>time(),'base_count'=>count($seq)];
}
function newSession(array $t,bool $auto,array $val): array {
    $s=['id'=>bin2hex(random_bytes(6)),'table_id'=>$t['id'],'last_seq'=>$t['seq'],'pending'=>null,'wins'=>0,'losses'=>0,'hands'=>0,'streak'=>0,'resets'=>0,'finished'=>false,'started'=>time(),'reason'=>'','auto'=>$auto,'wait'=>'','note'=>''];
    setPending($s,$t['seq'],$val); return $s;
}
function advanceSession(array &$st,?array $res,array $val): void {
    $s=$st['session']; if(!$s || !empty($s['finished']) || !$res || $res['stale']) return;
    $id=$s['table_id'];$found=null; foreach($res['tables'] as $t) if($t['id']===$id){$found=$t;break;}
    if(!$found){
        $best=!empty($s['auto'])?bestTable($res['tables']):null;
        if($best){ $s['finished']=true;$s['reason']='Bàn biến mất, tự đổi bàn';$st['session']=$s;
            $st['history'][]=['at'=>time(),'table'=>$id,'event'=>'Bàn biến mất khỏi API'];
            $st['session']=newSession($best,true,$val);$st['history'][]=['at'=>time(),'table'=>$best['id'],'event'=>'Tự đổi sang bàn '.$best['id']]; return; }
        $s['note']='Bàn không còn trong API, đang chờ xuất hiện lại'; $st['session']=$s; return;
    }
    $s['note']='';$seq=$found['seq'];$base=$s['last_seq'];
    if($seq!==$base){
        $new=syncNew($base,$seq);
        if($new===null){
            $s['resets']=($s['resets']??0)+1;$s['pending']=null;
            $st['history'][]=['at'=>time(),'table'=>$id,'event'=>'Bàn sang ván bài mới, đã đồng bộ lại (không chấm)'];
        } else {
            $nonTie=array_values(array_filter($new,fn($x)=>$x!=='T'));$ties=count($new)-count($nonTie);$pend=$s['pending'];
            if($pend && count($nonTie)>=1){
                $result=$nonTie[0];$win=($result===$pend['pick']);$s['hands']++;
                if($win){$s['wins']++;$s['streak']=max(0,(int)$s['streak'])+1;} else {$s['losses']++;$s['streak']=min(0,(int)$s['streak'])-1;}
                $st['totals']['hands']++; if($win) $st['totals']['wins']++;
                $st['history'][]=['at'=>time(),'table'=>$id,'hand'=>$s['hands'],'pick'=>$pend['pick'],'result'=>$result,'status'=>$win?'ĐÚNG':'SAI','wins'=>$s['wins'],'regime'=>$pend['meta']['regime']??'','strat'=>$pend['meta']['strategy']??''];
                if(count($nonTie)>1) $st['history'][]=['at'=>time(),'table'=>$id,'event'=>'Bỏ qua '.(count($nonTie)-1).' ván (poll chậm), không chấm bù'];
                $s['pending']=null;
            } elseif($ties>0 && count($nonTie)===0){
                $st['history'][]=['at'=>time(),'table'=>$id,'hand'=>$s['hands'],'pick'=>$pend['pick']??'—','result'=>'T','status'=>'HÒA','wins'=>$s['wins']];
            } elseif(!$pend){ /* chưa có lệnh để chấm */ }
        }
        $s['last_seq']=$seq;
    }
    setPending($s,$seq,$val); $st['session']=$s;
}
function trimHistory(array &$st): void { if(count($st['history'])>MAX_HISTORY) $st['history']=array_slice($st['history'],-MAX_HISTORY); }
function publicState(array $st): array {
    if($st['session']) unset($st['session']['last_seq']);
    $st['history']=array_slice($st['history'],-80); unset($st['ip_hash']); return $st;
}
function buildView(array $st,?array $res,array $val,string $req): ?array {
    if(!$res) return null; $s=$st['session']; $id=($s && empty($s['finished']))?$s['table_id']:$req; $t=null;
    if($id!=='') foreach($res['tables'] as $x) if($x['id']===$id){$t=$x;break;}
    if(!$t) $t=bestTable($res['tables']); if(!$t) return null;
    $v=tableView($t['seq']); $v['id']=$t['id']; $v['decision']=decide($t['seq'],$val); return $v;
}

/* ---------- Router API ---------- */
if (isset($_GET['api'])) {
    try {
        if ($_SERVER['REQUEST_METHOD']!=='POST') jsonOut(['ok'=>false,'error'=>'Phương thức không được hỗ trợ'],405);
        $body=json_decode((string)file_get_contents('php://input'),true) ?: [];
        if (!hash_equals((string)$_SESSION['csrf'],(string)($body['csrf']??''))) jsonOut(['ok'=>false,'error'=>'Phiên bảo mật hết hạn. Tải lại trang.'],403);
        $did=deviceId(); if($did==='') jsonOut(['ok'=>false,'error'=>'Thiết bị chưa được nhận diện. Tải lại trang.'],400);
        $action=(string)$_GET['api']; $today=date('Y-m-d');
        switch ($action) {
            case 'tables': {
                $res=fetchTables();$val=pooledValidation($res['tables']);$rank=[];
                foreach($res['tables'] as $t) $rank[]=['id'=>$t['id'],'count'=>count($t['seq']),'recent'=>array_slice($t['seq'],-10),'analysis'=>analyzeTable($t['seq'])];
                usort($rank,fn($a,$b)=>$b['analysis']['score']<=>$a['analysis']['score']);
                jsonOut(['ok'=>true,'tables'=>$rank,'stale'=>$res['stale'],'age'=>$res['age'],'engine'=>leaderboard($val),'server_time'=>time()]);
            }
            case 'debug': {
                $raw=httpGet(apiUrl());$j=json_decode($raw,true);$t=is_array($j)?normalizeTables($j):[];
                jsonOut(['ok'=>true,'order'=>getenv('BCR_ORDER')?:'oldest','json_valid'=>is_array($j),'raw_head'=>mb_substr($raw,0,1200),'tables'=>array_map(fn($x)=>['id'=>$x['id'],'n'=>count($x['seq']),'tail'=>implode('',array_slice($x['seq'],-14))],array_slice($t,0,40))]);
            }
            case 'status': {
                $apiErr='';$res=null; try{$res=fetchTables();}catch(Throwable $e){$apiErr=$e->getMessage();}
                $val=$res?pooledValidation($res['tables']):[];$req=trim((string)($body['view']??''));
                $st=mutateStore($storeFile,function(array &$db) use($did,$today,$res,$val){
                    $st=($db['devices'][$did]??[])+newDevice(); if($st['day']!==$today){$st['day']=$today;$st['used']=0;}
                    advanceSession($st,$res,$val); trimHistory($st); $db['devices'][$did]=$st; return $st;
                });
                jsonOut(['ok'=>true,'state'=>publicState($st),'view'=>buildView($st,$res,$val,$req),'api_error'=>$apiErr,'stale'=>$res['stale']??false,'server_time'=>time()]);
            }
            case 'start': {
                $vpn=vpnStatus(); if(!empty($vpn['blocked'])) jsonOut(['ok'=>false,'error'=>'Không hỗ trợ VPN/proxy/Tor. Hãy tắt VPN và thử lại.','vpn'=>$vpn],403);
                $tableId=trim((string)($body['table_id']??'')); if($tableId==='') throw new RuntimeException('Chưa chọn bàn.',400);
                $res=fetchTables();$val=pooledValidation($res['tables']);$auto=!empty($body['auto']);$t=null;
                if($tableId==='auto'){ $t=bestTable($res['tables']);$auto=true; if(!$t) throw new RuntimeException('Chưa có bàn đủ điều kiện dữ liệu (cần tối thiểu '.MIN_WARMUP.' kết quả Cái/Con).',409); }
                else { foreach($res['tables'] as $x) if($x['id']===$tableId){$t=$x;break;} if(!$t) throw new RuntimeException('Bàn không còn trong API. Hãy cập nhật danh sách.',409); }
                $st=mutateStore($storeFile,function(array &$db) use($did,$today,$t,$auto,$val){
                    $st=($db['devices'][$did]??[])+newDevice(); if($st['day']!==$today){$st['day']=$today;$st['used']=0;}
                    if($st['session'] && empty($st['session']['finished'])){$st['session']['finished']=true;$st['session']['reason']='Đổi bàn';}
                    $st['session']=newSession($t,$auto,$val);$st['used']++;
                    $st['history'][]=['at'=>time(),'table'=>$t['id'],'event'=>'Bắt đầu theo dõi'.($auto?' (tự động)':'')];
                    trimHistory($st); $db['devices'][$did]=$st; return $st;
                });
                jsonOut(['ok'=>true,'state'=>publicState($st),'view'=>buildView($st,$res,$val,''),'server_time'=>time()]);
            }
            case 'stop': {
                $st=mutateStore($storeFile,function(array &$db) use($did){
                    $st=($db['devices'][$did]??[])+newDevice();
                    if($st['session'] && empty($st['session']['finished'])){$st['session']['finished']=true;$st['session']['reason']='Người dùng dừng';$st['history'][]=['at'=>time(),'table'=>$st['session']['table_id'],'event'=>'Dừng thủ công'];}
                    $db['devices'][$did]=$st; return $st;
                });
                jsonOut(['ok'=>true,'state'=>publicState($st)]);
            }
            default: jsonOut(['ok'=>false,'error'=>'Hành động không hợp lệ'],404);
        }
    } catch (Throwable $e) {
        $c=(int)$e->getCode(); jsonOut(['ok'=>false,'error'=>$e->getMessage()],($c>=400&&$c<600)?$c:502);
    }
}
?>
<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#07070d"><title><?=htmlspecialchars(APP_NAME,ENT_QUOTES,'UTF-8')?></title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;600;800&display=swap" rel="stylesheet">
<style>
:root{--bg:#07070d;--card:#10101b;--line:#ffffff14;--tx:#f3f3fa;--mu:#8b8ba6;--lime:#c8ff3d;--vio:#7c5cff;--pink:#ff4fa3;--B:#ff4d5e;--P:#3d8bff;--T:#2fd5a0;--f:"Be Vietnam Pro",system-ui,-apple-system,"Segoe UI",sans-serif}
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
html{background:var(--bg)}
body{margin:0;min-height:100vh;color:var(--tx);font:14px/1.5 var(--f);font-variant-numeric:tabular-nums;background:radial-gradient(600px 420px at 8% -5%,#7c5cff40,transparent 70%),radial-gradient(520px 380px at 100% 8%,#ff4fa328,transparent 70%),var(--bg);background-attachment:fixed}
.wrap{max-width:720px;margin:auto;padding:calc(14px + env(safe-area-inset-top)) 12px calc(36px + env(safe-area-inset-bottom))}
button{font:inherit;cursor:pointer;color:inherit}
:focus-visible{outline:2px solid var(--lime);outline-offset:2px}
.top{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:14px;flex-wrap:wrap}
.brand{display:flex;align-items:center;gap:10px;min-width:0}
.logo{flex:none;width:44px;height:44px;border-radius:14px;display:grid;place-items:center;font-size:22px;background:linear-gradient(135deg,var(--vio),var(--pink));box-shadow:0 8px 24px #7c5cff55}
h1{margin:0;font:800 18px/1.1 var(--f);letter-spacing:-.2px}.sub{font-size:11px;color:var(--mu)}
.ctl{display:flex;align-items:center;gap:8px}
.pill{display:flex;align-items:center;gap:7px;font-size:12px;font-weight:600;padding:6px 11px;border-radius:99px;background:#ffffff0d;border:1px solid var(--line)}
.pill i{width:8px;height:8px;border-radius:50%;background:var(--T);animation:pulse 1.8s infinite}.pill.off i{background:var(--B);animation:none}
@keyframes pulse{0%{box-shadow:0 0 0 0 #2fd5a077}100%{box-shadow:0 0 0 8px #2fd5a000}}
.sw{display:flex;align-items:center;gap:7px;font-size:12px;font-weight:600;cursor:pointer;padding:6px 10px;border-radius:99px;background:#ffffff0d;border:1px solid var(--line)}
.sw input{position:absolute;opacity:0}.sw i{width:30px;height:18px;border-radius:99px;background:#ffffff26;position:relative;transition:.2s}.sw i::after{content:"";position:absolute;top:2px;left:2px;width:14px;height:14px;border-radius:50%;background:#fff;transition:.2s}
.sw input:checked+i{background:var(--lime)}.sw input:checked+i::after{left:14px;background:#10140a}.sw input:focus-visible+i{outline:2px solid var(--lime);outline-offset:2px}

.hero{position:relative;padding:18px 16px 16px;margin-bottom:12px;border-radius:28px;border:1.5px solid transparent;background:linear-gradient(#0d0d19,#0d0d19) padding-box,linear-gradient(135deg,var(--vio),var(--pink) 55%,var(--lime)) border-box;box-shadow:0 20px 50px #0009}
.tags{display:flex;gap:8px;flex-wrap:wrap}
.tag{font-size:12px;font-weight:600;padding:4px 11px;border-radius:99px;background:#ffffff10;border:1px solid var(--line)}.tag.rg{color:var(--lime);border-color:#c8ff3d44}
.pickrow{display:flex;align-items:center;gap:16px;margin:16px 0 6px}
.chip{--c:#2a2a3d;flex:none;width:92px;height:92px;border-radius:50%;display:grid;place-items:center;font:800 38px var(--f);color:#fff;background:radial-gradient(circle at 35% 28%,#ffffff40,transparent 40%),var(--c);box-shadow:0 10px 30px #0008,inset 0 0 0 3px #ffffff30,inset 0 0 0 9px #00000026}
.chip.B{--c:var(--B);box-shadow:0 10px 34px #ff4d5e66,inset 0 0 0 3px #ffffff30,inset 0 0 0 9px #00000026}.chip.P{--c:var(--P);box-shadow:0 10px 34px #3d8bff66,inset 0 0 0 3px #ffffff30,inset 0 0 0 9px #00000026}
.chip.pop{animation:pop .5s cubic-bezier(.2,1.5,.4,1)}@keyframes pop{from{transform:scale(.6) rotate(-30deg);opacity:.2}to{transform:none;opacity:1}}
.pick{font:800 clamp(30px,9vw,46px)/1.05 var(--f);letter-spacing:-1px}.pick.B{background:linear-gradient(90deg,#ff7a85,var(--B));-webkit-background-clip:text;background-clip:text;color:transparent}.pick.P{background:linear-gradient(90deg,#7db0ff,var(--P));-webkit-background-clip:text;background-clip:text;color:transparent}
.reason{font-size:12px;color:var(--mu);margin-top:4px}
.verify{display:flex;gap:6px;flex-wrap:wrap;margin:8px 0 2px}.verify .tag{font-size:11px}.tag.ok{color:#6ff0c1;border-color:#2fd5a055}.tag.no{color:#ffc766;border-color:#ffc76655}
.beads{display:flex;flex-wrap:wrap;gap:5px;margin:12px 0 4px;min-height:24px}
.bead{width:24px;height:24px;border-radius:50%;display:grid;place-items:center;font:700 10px var(--f);font-style:normal;color:#fff;background:var(--T)}.bead.B{background:var(--B)}.bead.P{background:var(--P)}
.tiles{display:grid;grid-template-columns:repeat(4,1fr);gap:8px;margin:12px 0}
.tile{padding:10px 6px;text-align:center;border-radius:16px;background:#ffffff09;border:1px solid var(--line)}.tile b{display:block;font:800 22px var(--f)}.tile span{font-size:11px;color:var(--mu)}
.acts{display:grid;grid-template-columns:1fr auto;gap:8px}
.btn{min-height:46px;padding:0 18px;border-radius:14px;border:1px solid var(--line);background:#ffffff0f;font-weight:700;transition:transform .12s,opacity .2s}
.btn:active:not(:disabled){transform:scale(.97)}.btn:disabled{opacity:.35;cursor:not-allowed}
.btn.go{border:0;color:#10140a;background:linear-gradient(135deg,var(--lime),#9dff6a);box-shadow:0 8px 26px #c8ff3d40}
.ago{margin-top:8px;font-size:11px;color:var(--mu);text-align:center}
.card{margin-bottom:12px;padding:16px;border-radius:24px;background:linear-gradient(160deg,#141424,#0d0d17);border:1px solid var(--line)}
.head{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-bottom:10px}.head h2{margin:0;font:800 16px var(--f)}
.mu{color:var(--mu);font-size:12px}
.link{min-height:32px;padding:0 12px;border-radius:99px;border:1px solid var(--line);background:#ffffff0d;font-size:12px;font-weight:600}
.bar{display:flex;height:10px;border-radius:99px;overflow:hidden;background:#ffffff14;margin:6px 0 4px}.bar i{display:block;height:100%}
.leg{display:flex;justify-content:space-between;font-size:12px;font-weight:600}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:12px}
.box{padding:10px 12px;border-radius:14px;background:#ffffff08;border:1px solid var(--line);font-size:12px}.box b{display:block;margin-bottom:2px;font-size:12px}
.dots{display:flex;gap:3px;flex-wrap:wrap;margin-top:6px}.dot{width:12px;height:12px;border-radius:50%;background:var(--P)}.dot.R{background:var(--B)}
.eng{display:grid;gap:9px}
.er{display:grid;grid-template-columns:1fr auto;gap:2px 10px;font-size:12px}.er b{font-weight:600}
.track{grid-column:1/-1;position:relative;height:8px;border-radius:99px;background:#ffffff14}.track i{position:absolute;left:0;top:0;bottom:0;border-radius:99px;background:linear-gradient(90deg,var(--vio),var(--pink))}.track u{position:absolute;top:-3px;bottom:-3px;width:2px;background:var(--lime)}
.er.best b{color:var(--lime)}
.list{display:grid;gap:8px}
.row{display:grid;grid-template-columns:auto 1fr auto;align-items:center;gap:10px;padding:10px 12px;border-radius:16px;background:#ffffff08;border:1px solid var(--line);cursor:pointer}
.row.on{border-color:var(--lime);background:#c8ff3d0d}
.rank{font:800 16px var(--f);color:var(--mu);width:20px;text-align:center}.row strong{font-size:13px}.row .tg{font-size:11px;color:var(--mu)}
.row .beads{margin:5px 0 3px;gap:3px;min-height:0}.row .bead{width:17px;height:17px;font-size:8px}
.rt{display:grid;justify-items:end;gap:5px}.sc{font:800 15px var(--f);color:var(--lime)}
.pick-btn{min-height:30px;padding:0 12px;border-radius:99px;border:0;background:var(--lime);color:#10140a;font-weight:800;font-size:12px}
.hist{display:grid;gap:7px}.item{display:grid;grid-template-columns:42px 1fr auto;align-items:center;gap:8px;padding:9px 11px;border-radius:12px;background:#ffffff08;font-size:12px}.item time{color:var(--mu)}
.st{font-weight:800;font-size:11px;padding:3px 9px;border-radius:99px;border:1px solid currentColor}.ok2{color:#6ff0c1}.bad{color:#ff8a94}.draw{color:#ffc766}.info{color:var(--mu)}
details{border-top:1px solid var(--line);padding:10px 0}details:first-of-type{border-top:0}summary{cursor:pointer;font-weight:700;font-size:13px}details p,details li{font-size:12.5px;color:#c4c4d8;margin:6px 0}details ul{margin:4px 0;padding-left:18px}
pre{white-space:pre-wrap;word-break:break-all;font-size:11px;background:#00000040;padding:10px;border-radius:12px;max-height:260px;overflow:auto}
.note{margin:8px 6px;text-align:center;font-size:11.5px;color:var(--mu);line-height:1.6}
.toast{position:fixed;left:50%;bottom:calc(18px + env(safe-area-inset-bottom));transform:translate(-50%,30px);max-width:min(92vw,460px);padding:12px 16px;border-radius:14px;font-size:13px;font-weight:600;background:#17172a;border:1px solid var(--lime);opacity:0;pointer-events:none;transition:.25s;z-index:9}
.toast.show{opacity:1;transform:translate(-50%,0)}.toast.bad{border-color:var(--B)}
@media(min-width:760px){.wrap{max-width:820px}}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
</style></head><body><main class="wrap">

<header class="top"><div class="brand"><div class="logo" aria-hidden="true">♠</div><div><h1>Kiếm Lãi Cùng Denius</h1><div class="sub">Baccarat Analytics · @DENIUS09</div></div></div>
<div class="ctl"><label class="sw"><input type="checkbox" id="auto"><i></i><span>Tự động</span></label><div class="pill" id="online"><i></i><span>Đang kết nối</span></div></div></header>

<section class="hero" aria-live="polite">
  <div class="tags"><span class="tag" id="tbl">Chưa có bàn</span><span class="tag rg" id="rg">—</span></div>
  <div class="pickrow"><div class="chip" id="ball"><span>·</span></div><div><div class="pick" id="pick">Sẵn sàng</div><div class="reason" id="reason">Hệ thống đang tải dữ liệu bàn.</div></div></div>
  <div class="verify" id="verify"></div>
  <div class="beads" id="road"></div>
  <div class="tiles"><div class="tile"><b id="wins">0</b><span>Đúng</span></div><div class="tile"><b id="loss">0</b><span>Sai</span></div><div class="tile"><b id="rate">--</b><span>Tỉ lệ thực</span></div><div class="tile"><b id="streak">0</b><span>Chuỗi</span></div></div>
  <div class="acts"><button class="btn go" id="receive">⚡ Nhận bàn tốt nhất</button><button class="btn" id="stop" disabled>Dừng</button></div>
  <div class="ago" id="ago"></div>
</section>

<section class="card"><div class="head"><h2>Phân tích bàn</h2><span class="mu" id="anaTitle"></span></div><div id="ana"><div class="mu">Đang chờ dữ liệu.</div></div></section>

<section class="card"><div class="head"><h2>Kiểm chứng chiến thuật</h2></div><div class="eng" id="eng"><div class="mu">Đang tính.</div></div></section>

<section class="card"><div class="head"><h2>Xếp hạng bàn</h2><div class="ctl"><span class="mu" id="tableCount">-- bàn</span><button class="link" id="reload">↻ Cập nhật</button></div></div><div class="list" id="tables"><div class="mu">Chưa tải dữ liệu bàn.</div></div></section>

<section class="card"><div class="head"><h2>Lịch sử</h2><span class="mu">Mới nhất ở trên</span></div><div class="hist" id="history"><div class="mu">Chưa có lịch sử.</div></div></section>

<section class="card"><div class="head"><h2>Sổ tay phân tích</h2><button class="link" id="diagBtn">Chẩn đoán API</button></div>
<pre id="diag" hidden></pre>
<details><summary>Xác suất nền tảng</summary><p>8 bộ bài, Cái trả 0,95:1, Hòa 8:1. Cái 45,86%, Con 44,62%, Hòa 9,52%. Lợi thế nhà cái: Cái 1,06%, Con 1,24%, Hòa 14,36%. Tỉ lệ xuất hiện khác tỉ lệ thắng cược vì Cái bị trừ hoa hồng. Bỏ Hòa, Cái chiếm khoảng 50,7%: đó là mốc ngẫu nhiên của công cụ này.</p></details>
<details><summary>Các loại cầu</summary><ul><li>Bead Plate: từng kết quả theo thứ tự, gồm cả Hòa.</li><li>Big Road: gom thành cột các chuỗi liên tiếp.</li><li>Big Eye Boy, Small Road, Cockroach Pig: suy ra từ Big Road, nhìn lùi 1, 2, 3 cột. Đỏ là cấu trúc lặp, xanh là lệch. Hòa bị bỏ qua.</li><li>Đây là các bản tóm tắt của lịch sử, không phải ba nguồn dự báo độc lập, và không đổi toán học của ván sau.</li></ul></details>
<details><summary>8 trạng thái bàn</summary><p>Bệt, Luân phiên, Lệch xu hướng, Vừa gãy bệt, Chuyển trạng thái, Hỗn loạn, Ổn định, Hỗn hợp. Công cụ chấm điểm riêng từng chiến thuật theo từng trạng thái thay vì dùng một công thức cho tất cả.</p></details>
<details><summary>Sai lầm cần tránh</summary><ul><li>Cho rằng bệt dài sắp gãy, hoặc luân phiên sẽ tiếp tục.</li><li>Lấy tỉ lệ 10 ván gần nhất làm xác suất ván tiếp theo.</li><li>Dùng Martingale để gỡ chuỗi thua.</li><li>Đánh giá bằng vài chục ván, hoặc công bố tỉ lệ thắng mà không nói số mẫu.</li><li>Gộp Hòa sai vào lịch sử Cái/Con.</li></ul></details>
<details><summary>Cách đọc bảng kiểm chứng</summary><p>Mỗi chiến thuật được chạy lại trên toàn bộ lịch sử mọi bàn, ván nào chỉ dùng dữ liệu trước ván đó. Vạch vàng là mốc ngẫu nhiên 50,7%. Chỉ khi z đạt ngưỡng cao (đã hiệu chỉnh cho 9 chiến thuật) mới được gắn nhãn vượt mốc. Mẫu càng nhỏ, kết quả càng dễ là may rủi.</p></details>
<details><summary>Quản lý vốn</summary><p>Kỷ luật dừng và giới hạn vốn quan trọng hơn bất kỳ phương pháp nào. Không có cách nào bảo đảm thắng, mỗi ván là một sự kiện gần như độc lập. Chỉ chơi bằng số tiền bạn chấp nhận mất.</p></details></section>
<p class="note">Công cụ thống kê và ghi nhận kết quả. Lệnh chỉ là tham chiếu, không phải cam kết thắng. Kiểm tra quy định tại nơi bạn sống trước khi tham gia cá cược.</p>
</main><div class="toast" id="toast" role="status" aria-live="assertive"></div>

<script>
(()=>{'use strict';
const $=id=>document.getElementById(id);const CSRF=<?=json_encode($csrf)?>,API='?api=',POLL=<?=POLL_MS?>;
let device=localStorage.getItem('denius_device_id');
if(!device){device=(crypto.randomUUID?crypto.randomUUID():'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,c=>{const r=Math.random()*16|0;return(c==='x'?r:(r&3|8)).toString(16)})).replace(/[^a-f0-9-]/gi,'');localStorage.setItem('denius_device_id',device)}
const RG={STREAK:'Bệt',ALTERNATING:'Luân phiên',TREND:'Lệch xu hướng',REVERSAL:'Vừa gãy bệt',TRANSITION:'Chuyển trạng thái',CHAOTIC:'Hỗn loạn',STABLE:'Ổn định',MIXED:'Hỗn hợp'};
let state=null,view=null,tables=[],engine=null,viewId='',auto=localStorage.getItem('denius_auto')!=='0',lastOk=0,loops=0,busy=false,backoff=0,lastPick='',lastErr='',tt;
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const beads=(a,n=30)=>(a||[]).slice(-n).map(x=>`<i class="bead ${esc(x)}">${esc(x)}</i>`).join('');
const pct=(a,b)=>b?(a*100/b).toFixed(1)+'%':'--';
const sd=(v,d=1)=>(v>0?'+':'')+Number(v).toFixed(d);
function toast(m,bad=true){const t=$('toast');t.textContent=m;t.className='toast show'+(bad?' bad':'');clearTimeout(tt);tt=setTimeout(()=>t.className='toast',4200)}
function setOnline(s,good=true){$('online').className='pill'+(good?'':' off');$('online').lastElementChild.textContent=s}
async function call(action,body={}){const ctl=new AbortController(),to=setTimeout(()=>ctl.abort(),40000);
 try{const r=await fetch(API+action,{method:'POST',headers:{'Content-Type':'application/json','X-Denius-Device':device},body:JSON.stringify({...body,csrf:CSRF}),cache:'no-store',signal:ctl.signal});
  let j;try{j=await r.json()}catch{throw new Error('Máy chủ trả dữ liệu lỗi (HTTP '+r.status+')')}
  if(r.status===403&&/Phiên bảo mật/.test(j.error||''))setTimeout(()=>location.reload(),1500);
  if(!r.ok||!j.ok)throw new Error(j.error||'Có lỗi xảy ra');return j}
 finally{clearTimeout(to)}}

function render(){
 const s=state?.session,active=!!(s&&!s.finished),pend=active?s.pending:null,meta=pend?.meta||view?.decision?.meta;
 $('auto').checked=auto;
 $('tbl').textContent=active?'Bàn '+s.table_id+(s.auto?' · tự động':''):(view?'Gợi ý · Bàn '+view.id:'Chưa có bàn');
 $('rg').textContent=view?(RG[view.regime]||view.regime):'—';
 const pk=pend?.pick||'';const b=$('ball');b.firstElementChild.textContent=pk||'·';b.className='chip '+pk;
 if(pk&&pk!==lastPick){b.classList.add('pop');b.addEventListener('animationend',()=>b.classList.remove('pop'),{once:true})}lastPick=pk;
 $('pick').className='pick '+pk;
 $('pick').textContent=pend?(pk==='B'?'Cái · Banker':'Con · Player'):(active?'Đang chờ lệnh':'Sẵn sàng');
 $('reason').textContent=pend?pend.reason:(active?(s.note||s.wait||'Đang chờ ván mới từ bàn.'):(view?.decision?.reason||'Nhấn Nhận bàn hoặc bật Tự động.'));
 $('verify').innerHTML=meta&&meta.n?`<span class="tag">Kiểm chứng ${meta.acc}%</span><span class="tag">${meta.n} ván</span><span class="tag">z ${sd(meta.z,2)}</span><span class="tag ${meta.significant?'ok':'no'}">${meta.significant?'Vượt mốc '+meta.baseline+'%':'Chưa khác ngẫu nhiên'}</span>`:'';
 $('road').innerHTML=view?beads(view.seq):'<span class="mu">10 kết quả gần nhất sẽ hiện ở đây</span>';
 const w=s?.wins||0,l=s?.losses||0;$('wins').textContent=w;$('loss').textContent=l;$('rate').textContent=pct(w,w+l);$('streak').textContent=s?sd(s.streak||0,0):'0';
 $('stop').disabled=!active;$('receive').disabled=false;
 renderAna();renderHist();
}
function renderAna(){
 if(!view){return}const v=view,n=v.n||1;$('anaTitle').textContent='Bàn '+v.id+' · '+v.n+' ván Cái/Con';
 const pB=v.b*100/n,pP=v.p*100/n,tot=v.n+v.t,pT=tot?v.t*100/tot:0,tr=v.trans;
 const nx=(a,c)=>{const t=tr[a+'B']+tr[a+'P'];return t?(tr[a+c]*100/t).toFixed(0)+'%':'--'};
 const dr=(t,k)=>`<div class="box"><b>${t}</b><div class="dots">${(v.derived[k]||[]).map(x=>`<i class="dot ${x}"></i>`).join('')||'<span class="mu">Chưa đủ</span>'}</div></div>`;
 $('ana').innerHTML=`<div class="bar"><i style="width:${pB}%;background:var(--B)"></i><i style="width:${pP}%;background:var(--P)"></i></div><div class="leg"><span style="color:var(--B)">Cái ${pB.toFixed(1)}%</span><span style="color:var(--P)">Con ${pP.toFixed(1)}%</span><span style="color:var(--T)">Hòa ${pT.toFixed(1)}%</span></div>
 <div class="grid2"><div class="box"><b>Sau Cái ra</b>Cái ${nx('B','B')} · Con ${nx('B','P')}</div><div class="box"><b>Sau Con ra</b>Cái ${nx('P','B')} · Con ${nx('P','P')}</div><div class="box"><b>Bệt dài nhất</b>${v.longest} ván</div><div class="box"><b>Bệt trung bình</b>${v.avg_run} ván</div></div>
 <div class="grid2" style="grid-template-columns:repeat(3,1fr)">${dr('Big Eye','r1')}${dr('Small','r2')}${dr('Cockroach','r3')}</div>
 <div class="mu" style="margin-top:8px">Cầu phụ nghiêng: Cái ${v.proj.B} đỏ · Con ${v.proj.P} đỏ (đỏ = cấu trúc lặp)</div>`;
}
function renderEngine(){
 if(!engine)return;const e=engine,lo=44,hi=60,pos=x=>Math.max(0,Math.min(100,(x-lo)/(hi-lo)*100));
 $('eng').innerHTML=`<div class="mu">Mốc ngẫu nhiên ${e.baseline}% (vạch vàng). Chạy lại trên toàn bộ lịch sử các bàn, mỗi ván chỉ dùng dữ liệu trước nó.</div>`+e.rows.map((r,i)=>`<div class="er ${i?'':'best'}"><b>${esc(r.label)}</b><span>${r.acc}% · n=${r.n} · z ${sd(r.z,1)}</span><div class="track"><i style="width:${pos(r.acc)}%"></i><u style="left:${pos(e.baseline)}%"></u></div></div>`).join('');
}
function renderTables(){
 $('tableCount').textContent=tables.length+' bàn';const cur=state?.session&&!state.session.finished?state.session.table_id:'';
 $('tables').innerHTML=tables.length?tables.map((t,i)=>`<div class="row ${(cur===t.id||(!cur&&viewId===t.id))?'on':''}" data-id="${esc(t.id)}" data-act="view"><div class="rank">${i+1}</div><div><strong>Bàn ${esc(t.id)}</strong><div class="beads">${beads(t.recent,10)}</div><div class="tg">${esc(RG[t.analysis.regime]||'')} · ${esc(t.analysis.detail)}</div></div><div class="rt"><span class="sc">${Number(t.analysis.score).toFixed(0)}</span><button class="pick-btn" data-id="${esc(t.id)}" data-act="start">Nhận</button></div></div>`).join(''):'<div class="mu">API chưa có dữ liệu bàn. Thử Chẩn đoán API.</div>';
}
function renderHist(){
 $('history').innerHTML=(state?.history||[]).slice().reverse().map(x=>{const st=x.status||x.event||'';const c=st==='ĐÚNG'?'ok2':st==='SAI'?'bad':st==='HÒA'?'draw':'info';
  const txt=x.hand?`<b>Bàn ${esc(x.table)}</b> · Tay ${esc(x.hand)} · ${x.pick==='B'?'Cái':x.pick==='P'?'Con':esc(x.pick)} → ${x.result==='B'?'Cái':x.result==='P'?'Con':'Hòa'}`:`<b>Bàn ${esc(x.table)}</b> · ${esc(x.event||'')}`;
  return `<div class="item"><time>${new Date(x.at*1000).toLocaleTimeString('vi-VN',{hour:'2-digit',minute:'2-digit'})}</time><span>${txt}</span>${x.status?`<span class="st ${c}">${esc(st)}</span>`:''}</div>`}).join('')||'<div class="mu">Chưa có lịch sử.</div>';
}
async function loadTables(){try{const j=await call('tables');tables=j.tables||[];engine=j.engine||engine;renderTables();renderEngine()}catch(e){if(e.message!==lastErr){lastErr=e.message;toast(e.message)}}}
async function refresh(){if(busy)return;busy=true;
 try{const j=await call('status',{view:viewId});state=j.state;view=j.view||view;lastOk=Date.now();
  setOnline(j.api_error?'API lỗi · giữ dữ liệu cũ':(j.stale?'Dữ liệu đệm':'Trực tuyến'),!j.api_error);
  if(j.api_error&&j.api_error!==lastErr){lastErr=j.api_error;toast(j.api_error)}else if(!j.api_error)lastErr='';
  render();renderTables();
  const active=state.session&&!state.session.finished;
  if(auto&&!active&&!j.api_error&&Date.now()>backoff)await startTable('auto',true);
  if(loops%5===0)await loadTables();
 }catch(e){setOnline('Mất kết nối',false)}finally{busy=false;loops++}}
async function startTable(id,quiet){try{const j=await call('start',{table_id:id,auto:id==='auto'||auto});state=j.state;viewId='';view=j.view||view;render();renderTables();if(!quiet)toast('Đã nhận bàn '+state.session.table_id,false)}catch(e){backoff=Date.now()+15000;if(!quiet)toast(e.message)}}
$('receive').onclick=()=>startTable('auto');
$('stop').onclick=async()=>{try{auto=false;localStorage.setItem('denius_auto','0');const j=await call('stop');state=j.state;render();renderTables()}catch(e){toast(e.message)}};
$('auto').onchange=e=>{auto=e.target.checked;localStorage.setItem('denius_auto',auto?'1':'0');backoff=0;if(auto)refresh()};
$('reload').onclick=async()=>{$('reload').disabled=true;await loadTables();$('reload').disabled=false};
$('tables').onclick=e=>{const b=e.target.closest('[data-id]');if(!b)return;if(b.dataset.act==='start')startTable(b.dataset.id);else{viewId=b.dataset.id;refresh()}};
$('diagBtn').onclick=async()=>{const p=$('diag');p.hidden=false;p.textContent='Đang kiểm tra API...';try{const j=await call('debug');p.textContent='JSON hợp lệ: '+j.json_valid+' · Thứ tự: '+j.order+' (đổi bằng biến BCR_ORDER=newest nếu lịch sử bị ngược)\n\n'+j.tables.map(t=>'Bàn '+t.id+' ('+t.n+'): ...'+t.tail).join('\n')+'\n\nDữ liệu thô:\n'+j.raw_head}catch(e){p.textContent='Lỗi: '+e.message}};
(async function loop(){await refresh();setTimeout(loop,POLL)})();
document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh()});
setInterval(()=>{$('ago').textContent=lastOk?'Cập nhật '+Math.round((Date.now()-lastOk)/1000)+'s trước · quét mỗi '+POLL/1000+'s':''},1000);
})();
</script></body></html>
