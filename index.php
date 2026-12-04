<?php
declare(strict_types=1);
/**
 * KIẾM LÃI CÙNG DENIUS — single-file PHP application
 * Configure BCR_API_URL, BCR_DATA_DIR and optionally IPQS_API_KEY as environment variables.
 * Persistent storage is server-side JSON with flock; use a Render persistent disk for durability.
 */
const APP_NAME = 'Kiếm Lãi Cùng Denius 🥇';
const DEFAULT_API = 'https://bcrsexy.onrender.com/api/baccarat/';
const DAILY_LIMIT = 6;
const COOLDOWN_SECONDS = 20 * 60;
const POLL_SECONDS = 7000;
const WIN_TARGET = 5;

$storeDir = getenv('BCR_DATA_DIR') ?: (sys_get_temp_dir() . '/denius-bcr-data');
if (!is_dir($storeDir)) { @mkdir($storeDir, 0700, true); }
$storeFile = $storeDir . '/state.json';

session_name('denius_bcr_session');
session_set_cookie_params(['lifetime'=>0,'path'=>'/','secure'=>(!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'),'httponly'=>true,'samesite'=>'Lax']);
session_start();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

function jsonOut(array $data, int $status=200): never {
    http_response_code($status); header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    echo json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit;
}
function readStore(string $file): array {
    $fp = fopen($file, 'c+'); if (!$fp) return ['devices'=>[]];
    flock($fp, LOCK_SH); $raw = stream_get_contents($fp); flock($fp, LOCK_UN); fclose($fp);
    $v = json_decode($raw ?: '', true); return is_array($v) ? $v : ['devices'=>[]];
}
function writeStore(string $file, array $data): bool {
    $fp = fopen($file, 'c+'); if (!$fp) return false;
    if (!flock($fp, LOCK_EX)) { fclose($fp); return false; }
    ftruncate($fp, 0); rewind($fp);
    $ok = fwrite($fp, json_encode($data, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) !== false;
    fflush($fp); flock($fp, LOCK_UN); fclose($fp); return $ok;
}
function deviceId(): string {
    $id = (string)($_SERVER['HTTP_X_DENIUS_DEVICE'] ?? '');
    if (!preg_match('/^[a-f0-9-]{24,64}$/i', $id)) return '';
    return hash('sha256', $id);
}
function clientIp(): string {
    // Do not trust X-Forwarded-For supplied by arbitrary clients. Configure trusted proxy handling at the host if needed.
    return (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown');
}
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
function apiUrl(): string { return getenv('BCR_API_URL') ?: DEFAULT_API; }
function fetchApi(): array {
    $url = apiUrl();
    if (!filter_var($url,FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)),['http','https'],true)) throw new RuntimeException('BCR_API_URL không hợp lệ');
    $ch = curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>18,CURLOPT_HTTPHEADER=>['Accept: application/json','Cache-Control: no-cache'],CURLOPT_USERAGENT=>'DeniusBCR/1.0']);
    $raw = curl_exec($ch); $err = curl_error($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($raw === false || $code < 200 || $code >= 300) throw new RuntimeException('API không phản hồi hợp lệ'.($err?': '.$err:' (HTTP '.$code.')'));
    $j=json_decode((string)$raw,true); if (!is_array($j)) throw new RuntimeException('API trả về JSON không hợp lệ');
    return normalizeTables($j);
}
function normalizeResult($v): string {
    if (is_array($v)) $v = $v['result'] ?? $v['ket_qua'] ?? $v['winner'] ?? $v['name'] ?? '';
    $s = mb_strtolower(trim((string)$v),'UTF-8');
    if (preg_match('/^(b|banker|bank|庄|庄家)/u',$s)) return 'B';
    if (preg_match('/^(p|player|play|闲|闲家)/u',$s)) return 'P';
    if (preg_match('/^(t|tie|draw|hoa|hòa|和)/u',$s)) return 'T';
    return '';
}
function extractSeq($v): array {
    if (is_array($v)) { $out=[]; foreach($v as $x){$r=normalizeResult($x);if($r!=='')$out[]=$r;} return $out; }
    $s=(string)$v; $out=[];
    if (preg_match_all('/Banker|Player|Tie|Bank|Play|B|P|T|Hòa|Hoa/iu',$s,$m)) foreach($m[0] as $x){$r=normalizeResult($x);if($r!=='')$out[]=$r;}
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
        $seq=$o['history']??$o['results']??$o['result']??$o['ket_qua']??$o['kq']??$o['road']??$o['cau']??$o['shoe']??[];
        $out[]=['id'=>(string)$id,'seq'=>extractSeq($seq),'updated'=>$o['time']??$o['updatedAt']??$o['timestamp']??null];
    }
    return $out;
}
function runsOf(array $s): array {
    $r=[]; foreach($s as $x){if($x==='T')continue;$n=count($r);if($n && $r[$n-1]['v']===$x)$r[$n-1]['n']++;else $r[]=['v'=>$x,'n'=>1];}return $r;
}
function entropyOf(array $s): float {
    $s=array_values(array_filter($s,fn($x)=>$x!=='T'));$n=count($s);if(!$n)return 1.0;
    $b=count(array_filter($s,fn($x)=>$x==='B'))/$n;$p=1-$b;$h=0;
    foreach([$b,$p] as $v) if($v>0)$h-=$v*log($v,2); return $h;
}
function analyzeTable(array $s): array {
    $q=array_values(array_filter($s,fn($x)=>$x!=='T'));$n=count($q);
    if($n<12)return ['score'=>0,'label'=>'Thiếu dữ liệu','detail'=>'Cần tối thiểu 12 kết quả Banker/Player','usable'=>false,'signal'=>'WAIT','confidence'=>0];
    $last=array_slice($q,-20);$recent=array_slice($q,-8);$runs=runsOf($q);$tail=end($runs)?:['v'=>'B','n'=>0];
    $flip=0;for($i=1;$i<count($recent);$i++)if($recent[$i]!==$recent[$i-1])$flip++;
    $chop=$flip/max(1,count($recent)-1);$b20=count(array_filter($last,fn($x)=>$x==='B'))/count($last);
    $b8=count(array_filter($recent,fn($x)=>$x==='B'))/count($recent);
    $runLens=array_column(array_slice($runs,-8),'n');$avg=$runLens?array_sum($runLens)/count($runLens):1;
    $switches=0;for($i=1;$i<count($runs);$i++)if($runs[$i]['v']!==$runs[$i-1]['v'])$switches++;
    $alternation=$switches/max(1,count($runs)-1);
    $tieRatio=count(array_filter(array_slice($s,-20),fn($x)=>$x==='T'))/max(1,count(array_slice($s,-20)));
    $consistency=1-abs($b20-.5)*2; // descriptive balance, not predictive probability
    $stability=max(0,1-abs($chop-.5)*2);
    $sample=min(1,$n/60);
    // Score ranks table quality/observability, not chance of winning next hand.
    $quality=(0.28*$sample + 0.22*$stability + 0.18*(1-min(1,$tieRatio*3)) + 0.17*(1-min(1,abs($b8-$b20)*2)) + 0.15*(1-min(1,abs($tail['n']-$avg)/4)))*100;
    $label=$quality>=72?'Dữ liệu ổn định':($quality>=55?'Có thể theo dõi':'Nhiễu / biến động');
    $shape=$tail['n']>=3?'Bệt '.$tail['v'].$tail['n']:($chop>=.72?'Luân phiên mạnh':($alternation<.35?'Lặp cụm':'Hỗn hợp'));
    return ['score'=>round($quality,1),'label'=>$label,'detail'=>$shape.' · '.$n.' kết quả · hòa '.round($tieRatio*100,1).'%','usable'=>$n>=20 && $quality>=48,'signal'=>'WAIT','confidence'=>0,'stats'=>['samples'=>$n,'chop'=>round($chop,3),'alternation'=>round($alternation,3),'tie'=>round($tieRatio,3),'entropy'=>round(entropyOf($recent),3)]];
}
function predictNext(array $s): array {
    // Baccarat roads describe history; they do not establish a reliable next-hand edge.
    // Output a neutral WAIT unless the user is using this as a recorded statistical experiment.
    $q=array_values(array_filter($s,fn($x)=>$x!=='T'));$n=count($q);
    if($n<20)return ['pick'=>'WAIT','reason'=>'Chưa đủ 20 kết quả không hòa để đánh giá.','confidence'=>0];
    $tail=end(runsOf($q))?:['v'=>'B','n'=>0];
    $last12=array_slice($q,-12);$b=count(array_filter($last12,fn($x)=>$x==='B'));
    $p=count($last12)-$b;
    $diff=abs($b-$p);
    if($diff<3)return ['pick'=>'WAIT','reason'=>'Tín hiệu hai phía cân bằng; không phát lệnh.','confidence'=>0];
    if($tail['n']>=5)return ['pick'=>'WAIT','reason'=>'Chuỗi kéo dài; ưu tiên đứng ngoài thay vì đoán gãy bệt.','confidence'=>0];
    // Historical majority is only a descriptive baseline, not a predictive edge.
    $pick=$b>$p?'B':'P';
    return ['pick'=>$pick,'reason'=>'Mốc tham chiếu thống kê 12 ván; không phải xác suất thắng đã được chứng minh.','confidence'=>min(55,round(50+$diff*0.8))];
}
function getDeviceState(array &$db,string $did): array {
    if(!isset($db['devices'][$did]))$db['devices'][$did]=['day'=>'','used'=>0,'last_start'=>0,'session'=>null,'history'=>[],'ip_hash'=>''];
    return $db['devices'][$did];
}

if (isset($_GET['api'])) {
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        $body=json_decode((string)file_get_contents('php://input'),true) ?: [];
        if (!hash_equals((string)$_SESSION['csrf'],(string)($body['csrf']??''))) jsonOut(['ok'=>false,'error'=>'Phiên bảo mật hết hạn. Tải lại trang.'],403);
        $did=deviceId(); if($did==='')jsonOut(['ok'=>false,'error'=>'Thiết bị chưa được nhận diện. Tải lại trang.'],400);
        $action=(string)($_GET['api']);
        $vpn=vpnStatus(); if(!empty($vpn['blocked']))jsonOut(['ok'=>false,'error'=>'Không hỗ trợ VPN/proxy/Tor. Hãy tắt VPN và thử lại.','vpn'=>$vpn],403);
        if($action==='tables'){
            try{$tables=fetchApi();$rank=[];foreach($tables as $t){$a=analyzeTable($t['seq']);$rank[]=['id'=>$t['id'],'count'=>count($t['seq']),'recent'=>array_slice($t['seq'],-10),'analysis'=>$a];}
                usort($rank,fn($a,$b)=>$b['analysis']['score']<=>$a['analysis']['score']);jsonOut(['ok'=>true,'tables'=>$rank,'vpn'=>$vpn,'server_time'=>time()]);
            }catch(Throwable $e){jsonOut(['ok'=>false,'error'=>$e->getMessage()],502);}
        }
        $db=readStore($storeFile);$st=getDeviceState($db,$did);$today=date('Y-m-d');
        if($st['day']!==$today){$st['day']=$today;$st['used']=0;}
        if($action==='start'){
            if($st['session'] && empty($st['session']['finished']))jsonOut(['ok'=>false,'error'=>'Bạn đang có một phiên chưa kết thúc.'],409);
            if((int)$st['used']>=DAILY_LIMIT)jsonOut(['ok'=>false,'error'=>'Đã dùng hết 6 lượt hôm nay. Hãy quay lại ngày mai.','used'=>$st['used']],429);
            $remain=COOLDOWN_SECONDS-(time()-(int)$st['last_start']);if($st['last_start'] && $remain>0)jsonOut(['ok'=>false,'error'=>'Đang hồi chiêu. Vui lòng chờ '.ceil($remain/60).' phút.','cooldown'=>$remain],429);
            $tableId=trim((string)($body['table_id']??''));if($tableId==='')jsonOut(['ok'=>false,'error'=>'Chưa chọn bàn.'],400);
            try{$tables=fetchApi();$found=null;foreach($tables as $t)if($t['id']===$tableId){$found=$t;break;}if(!$found)jsonOut(['ok'=>false,'error'=>'Bàn không còn trong API. Hãy nhận bàn lại.'],409);
                $initial=predictNext($found['seq']);
                $st['session']=['id'=>bin2hex(random_bytes(8)),'table_id'=>$tableId,'base_seq'=>$found['seq'],'last_seq'=>$found['seq'],'pending'=>($initial['pick']!=='WAIT'?['pick'=>$initial['pick'],'reason'=>$initial['reason'],'confidence'=>$initial['confidence'],'base_count'=>count($found['seq'])]:null),'wins'=>0,'hands'=>0,'finished'=>false,'started'=>time(),'reason'=>''];
                $st['used']++;$st['last_start']=time();$st['ip_hash']=hash('sha256',clientIp());$st['history'][]=['at'=>time(),'table'=>$tableId,'event'=>'Bắt đầu phiên'];
                $db['devices'][$did]=$st;writeStore($storeFile,$db);jsonOut(['ok'=>true,'state'=>$st,'message'=>'Đã bắt đầu phiên.']);
            }catch(Throwable $e){jsonOut(['ok'=>false,'error'=>$e->getMessage()],502);}
        }
        if($action==='stop'){
            if($st['session']){$st['session']['finished']=true;$st['session']['reason']='Người dùng dừng';$st['history'][]=['at'=>time(),'table'=>$st['session']['table_id'],'event'=>'Dừng thủ công'];}
            $db['devices'][$did]=$st;writeStore($storeFile,$db);jsonOut(['ok'=>true,'state'=>$st]);
        }
        if($action==='status'){
            try{
                if($st['session'] && empty($st['session']['finished'])){
                    $tables=fetchApi();$sid=$st['session']['table_id'];$found=null;foreach($tables as $t)if($t['id']===$sid){$found=$t;break;}
                    if($found){$seq=$found['seq'];$base=$st['session']['last_seq'];
                        if(count($seq)>count($base) && array_slice($seq,0,count($base))===$base){
                            $progress=$base;
                            $new=array_slice($seq,count($base));
                            foreach($new as $result){$sess=&$st['session'];
                                if($result==='T'){
                                    // Tie does not settle a Banker/Player call; keep the pending call alive.
                                    $st['history'][]=['at'=>time(),'table'=>$sid,'hand'=>$sess['hands'],'pick'=>$sess['pending']['pick']??'—','result'=>'T','status'=>'HÒA','wins'=>$sess['wins']];
                                } else {
                                    if($sess['pending']){$pick=$sess['pending']['pick'];$win=($result===$pick);$sess['hands']++;if($win)$sess['wins']++;
                                        $st['history'][]=['at'=>time(),'table'=>$sid,'hand'=>$sess['hands'],'pick'=>$pick,'result'=>$result,'status'=>$win?'ĐÚNG':'SAI','wins'=>$sess['wins']];$sess['pending']=null;
                                    }
                                    $progress[]=$result;
                                    if($sess['wins']>=WIN_TARGET){$sess['finished']=true;$sess['reason']='Đạt đủ 5 dự đoán đúng';}
                                    if(!$sess['finished']){$pred=predictNext($progress);if($pred['pick']!=='WAIT')$sess['pending']=['pick'=>$pred['pick'],'reason'=>$pred['reason'],'confidence'=>$pred['confidence'],'base_count'=>count($progress)];}
                                }
                                unset($sess);
                            }
                            $st['session']['last_seq']=$seq;
                        } elseif(count($seq)<count($base) || array_slice($seq,0,count($base))!==$base) {
                            $st['session']['finished']=true;$st['session']['reason']='Lịch sử API thay đổi hoặc bị làm mới; dừng để tránh chấm sai.';
                        }
                    }
                }
                $db['devices'][$did]=$st;writeStore($storeFile,$db);jsonOut(['ok'=>true,'state'=>$st,'vpn'=>$vpn,'server_time'=>time()]);
            }catch(Throwable $e){jsonOut(['ok'=>false,'error'=>$e->getMessage(),'state'=>$st],502);}
        }
        jsonOut(['ok'=>false,'error'=>'Hành động không hợp lệ'],404);
    }
    jsonOut(['ok'=>false,'error'=>'Phương thức không được hỗ trợ'],405);
}
$csrf=$_SESSION['csrf'];
?>
<!doctype html>
<html lang="vi"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><meta name="theme-color" content="#04130e"><title><?=htmlspecialchars(APP_NAME,ENT_QUOTES,'UTF-8')?></title>
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Be+Vietnam+Pro:wght@400;500;700&family=Playfair+Display:wght@600;800&display=swap" rel="stylesheet">
<style>
:root{--ink:#04130e;--felt:#0c3d2f;--felt2:#082b21;--brass:#d6b25e;--brass2:#f2dc9a;--ivory:#f5eedd;--mute:#8da89b;--line:#d6b25e33;--banker:#e0504f;--player:#4a86e8;--tie:#3fb07f;--serif:"Playfair Display",Georgia,serif}
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
html{background:var(--ink)}
body{margin:0;min-height:100vh;color:var(--ivory);font:15px/1.5 "Be Vietnam Pro",system-ui,-apple-system,"Segoe UI",sans-serif;background:radial-gradient(900px 520px at 50% -12%,#15614b 0,transparent 66%),var(--ink)}
.wrap{max-width:560px;margin:auto;padding:calc(18px + env(safe-area-inset-top)) 14px calc(40px + env(safe-area-inset-bottom))}
button{font:inherit;cursor:pointer}
:focus-visible{outline:2px solid var(--brass2);outline-offset:2px}

.top{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px}
.brand{display:flex;align-items:center;gap:12px;min-width:0}
.mono{flex:none;width:46px;height:46px;border-radius:50%;display:grid;place-items:center;font:800 24px var(--serif);color:#2a1d04;background:radial-gradient(circle at 35% 25%,var(--brass2),var(--brass) 55%,#9a7a2e);box-shadow:0 0 0 3px var(--ink),0 0 0 4px var(--brass),0 8px 22px #0007}
h1{margin:0;font:800 21px/1.1 var(--serif);letter-spacing:.2px;color:var(--brass2)}
.sub{font-size:12px;color:var(--mute);margin-top:3px}
.pill{flex:none;display:flex;align-items:center;gap:7px;font-size:12px;padding:6px 11px;border:1px solid var(--line);border-radius:99px;background:#0a2a20}
.pill i{width:8px;height:8px;border-radius:50%;background:var(--tie);box-shadow:0 0 0 3px #3fb07f33}
.pill.off i{background:var(--banker);box-shadow:0 0 0 3px #e0504f33}

.quota{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px 14px;margin-bottom:14px;border:1px solid var(--line);border-radius:14px;background:#08241b}
.pips{display:flex;gap:6px}.pips i{width:22px;height:22px;border-radius:50%;border:1.5px solid var(--brass);opacity:.45}.pips i.on{opacity:1;background:radial-gradient(circle at 35% 30%,var(--brass2),var(--brass));border-color:var(--brass2)}
.quota b{font-weight:700;font-size:13px}.quota .muted{display:block;font-size:12px}
.muted{color:var(--mute);font-size:12px}

.table{position:relative;margin-bottom:14px;padding:22px 16px 18px;border-radius:26px;text-align:center;background:radial-gradient(120% 90% at 50% 0,#13654d 0,var(--felt) 45%,var(--felt2) 100%);box-shadow:inset 0 0 0 1px var(--brass),inset 0 0 0 7px var(--felt2),inset 0 0 0 8px var(--line),0 18px 44px #0009}
.where{font:600 15px var(--serif);color:var(--brass2)}
.chip{--c:#1d3a2f;--c2:#0e2219;position:relative;width:136px;height:136px;margin:14px auto 12px;border-radius:50%;display:grid;place-items:center;font:800 54px var(--serif);color:var(--ivory);background:radial-gradient(circle,var(--c2) 0 54%,var(--c) 55% 100%);box-shadow:0 12px 28px #000a,inset 0 0 0 3px #ffffff22}
.chip::before{content:"";position:absolute;inset:0;border-radius:50%;background:repeating-conic-gradient(var(--ivory) 0 13deg,transparent 13deg 30deg);-webkit-mask:radial-gradient(circle,transparent 71%,#000 72% 94%,transparent 95%);mask:radial-gradient(circle,transparent 71%,#000 72% 94%,transparent 95%);opacity:.9}
.chip::after{content:"";position:absolute;inset:20px;border-radius:50%;border:2px dashed #f5eedd88}
.chip span{position:relative;z-index:1}
.chip.B{--c:var(--banker);--c2:#a42f2f}.chip.P{--c:var(--player);--c2:#2a5bb5}
.chip.pop{animation:pop .45s cubic-bezier(.2,1.4,.4,1)}
@keyframes pop{from{transform:scale(.7) rotate(-25deg);opacity:.2}to{transform:none;opacity:1}}
.pick{font:800 26px/1.15 var(--serif);color:var(--ivory)}
.reason{max-width:400px;margin:6px auto 0;font-size:13px;color:#b9cfc4}
.road{display:flex;justify-content:center;gap:6px;flex-wrap:wrap;min-height:26px;margin:14px 0 4px}
.bead{width:25px;height:25px;border-radius:50%;display:grid;place-items:center;font:700 11px "Be Vietnam Pro",sans-serif;font-style:normal;color:#fff;background:var(--tie)}
.bead.B{background:var(--banker)}.bead.P{background:var(--player)}.bead.T{background:var(--tie)}
.road .muted{align-self:center}

.stats{display:grid;grid-template-columns:repeat(3,1fr);margin:16px 0 18px;border-top:1px solid var(--line);border-bottom:1px solid var(--line)}
.stat{padding:12px 4px}.stat+.stat{border-left:1px solid var(--line)}
.stat b{display:block;font:800 26px var(--serif);color:var(--brass2)}.stat span{font-size:12px;color:var(--mute)}

.btn{min-height:48px;padding:0 16px;border-radius:14px;border:1px solid var(--line);background:#0a2a20;color:var(--ivory);font-weight:700;font-size:14px;transition:transform .12s,opacity .2s}
.btn:active:not(:disabled){transform:scale(.97)}.btn:disabled{opacity:.38;cursor:not-allowed}
.btn.gold{width:100%;border:0;color:#2a1d04;background:linear-gradient(180deg,var(--brass2),var(--brass) 60%,#a98332);box-shadow:0 8px 22px #d6b25e30,inset 0 1px 0 #fff8}
.btn.go{background:linear-gradient(180deg,#2fb487,#16835f);border:0;color:#04130e}
.pair{display:grid;grid-template-columns:1.4fr 1fr;gap:10px;margin-top:10px}

.card{margin-bottom:14px;padding:16px;border:1px solid var(--line);border-radius:20px;background:linear-gradient(160deg,#0d2e24,#071c15)}
.head{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px}
.head h2{margin:0;font:600 18px var(--serif);color:var(--brass2)}
.link{min-height:36px;padding:0 12px;border-radius:99px;border:1px solid var(--line);background:transparent;color:var(--ivory);font-size:12px}.link:disabled{opacity:.4}
.list{display:grid;gap:8px}
.row{display:grid;grid-template-columns:auto 1fr auto;align-items:center;gap:12px;padding:11px 12px;border:1px solid #d6b25e22;border-radius:14px;background:#06180f}
.row.best{border-color:var(--brass);background:#152a1b;box-shadow:0 0 0 1px #d6b25e44}
.rank{font:800 18px var(--serif);color:var(--brass);width:22px;text-align:center}
.row strong{font-size:14px}.row .tag{font-size:12px;color:var(--mute);margin-top:2px}.row .tag.good{color:#6fd3a5}
.row .road{justify-content:flex-start;margin:6px 0 4px;min-height:0;gap:4px}.row .bead{width:19px;height:19px;font-size:9px}
.ring{--v:0;width:48px;height:48px;border-radius:50%;display:grid;place-items:center;background:conic-gradient(var(--brass) calc(var(--v)*1%),#d6b25e22 0);position:relative;font-weight:700;font-size:13px;color:var(--brass2)}
.ring::before{content:"";position:absolute;inset:4px;border-radius:50%;background:#06180f}.ring span{position:relative}

.hist{display:grid;gap:8px}
.item{display:grid;grid-template-columns:44px 1fr auto;align-items:center;gap:10px;padding:10px 12px;border-radius:12px;background:#06180f;font-size:13px}
.item time{font-size:12px;color:var(--mute)}
.st{font-weight:700;font-size:12px;padding:3px 10px;border-radius:99px;border:1px solid currentColor}.ok{color:#6fd3a5}.bad{color:#ff8a86}.draw{color:var(--brass2)}.info{color:var(--mute)}

.note{margin:6px 6px 0;text-align:center;font-size:12px;line-height:1.6;color:var(--mute)}
.foot{margin:18px 6px 0;text-align:center;font-size:11px;color:#5f7d70}
.toast{position:fixed;left:50%;bottom:calc(20px + env(safe-area-inset-bottom));transform:translate(-50%,30px);max-width:min(92vw,460px);padding:12px 16px;border-radius:14px;font-size:13px;font-weight:500;background:#0a2a20;border:1px solid var(--brass);color:var(--ivory);opacity:0;pointer-events:none;transition:.25s;z-index:9}
.toast.show{opacity:1;transform:translate(-50%,0)}.toast.bad{border-color:var(--banker)}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
</style></head><body><main class="wrap">

<header class="top"><div class="brand"><div class="mono" aria-hidden="true">D</div><div><h1>Kiếm Lãi Cùng Denius</h1><div class="sub">Phân tích bàn Baccarat · @DENIUS09</div></div></div><div class="pill" id="online"><i></i><span>Đang kết nối</span></div></header>

<section class="quota" aria-label="Lượt hôm nay"><div><b id="quota">0/<?=DAILY_LIMIT?> lượt hôm nay</b><span class="muted" id="cooldown">Mỗi lượt cách nhau tối thiểu 20 phút.</span></div><div class="pips" id="pips"></div></section>

<section class="table" aria-live="polite">
  <div class="where" id="selected">Chưa có bàn</div>
  <div class="chip" id="ball"><span>·</span></div>
  <div class="pick" id="pick">Chưa sẵn sàng</div>
  <div class="reason" id="reason">Nhấn Nhận bàn để hệ thống phân tích và chọn bàn tốt nhất.</div>
  <div class="road" id="road"><span class="muted">10 kết quả gần nhất sẽ hiện ở đây</span></div>
  <div class="stats"><div class="stat"><b id="wins">0/<?=WIN_TARGET?></b><span>Đúng mục tiêu</span></div><div class="stat"><b id="hands">0</b><span>Tay đã chấm</span></div><div class="stat"><b id="used">0/<?=DAILY_LIMIT?></b><span>Lượt hôm nay</span></div></div>
  <button class="btn gold" id="receive">♠ Nhận bàn</button>
  <div class="pair"><button class="btn go" id="ready" disabled>✓ Sẵn sàng nhận lệnh</button><button class="btn" id="stop" disabled>Dừng phiên</button></div>
</section>
<p class="note" id="notice">Đây là công cụ thống kê và ghi nhận kết quả. Lịch sử bàn không bảo đảm được ván tiếp theo; khi thấy Chờ nghĩa là chưa có lệnh. Chỉ chơi trong khả năng của bạn.</p>

<section class="card" style="margin-top:16px"><div class="head"><h2>Xếp hạng bàn</h2><div style="display:flex;align-items:center;gap:10px"><span class="muted" id="tableCount">-- bàn</span><button class="link" id="reload">↻ Cập nhật</button></div></div><div class="muted" style="margin-bottom:10px">Xếp theo chất lượng dữ liệu, độ ổn định và mức nhiễu lịch sử.</div><div class="list" id="tables"><div class="muted">Chưa tải dữ liệu bàn.</div></div></section>

<section class="card"><div class="head"><h2>Lịch sử phiên</h2><span class="muted">Mới nhất ở trên</span></div><div class="hist" id="history"><div class="muted">Chưa có lịch sử.</div></div></section>

<p class="foot">Kiếm Lãi Cùng Denius · Admin @DENIUS09</p>
</main><div class="toast" id="toast" role="status" aria-live="assertive"></div>
<script>
(()=>{'use strict';const $=id=>document.getElementById(id);const CSRF=<?=json_encode($csrf)?>;const API='?api=';const LIMIT=<?=DAILY_LIMIT?>,TARGET=<?=WIN_TARGET?>,COOLDOWN=<?=COOLDOWN_SECONDS?>;
let device=localStorage.getItem('denius_device_id');if(!device){device=(crypto.randomUUID?crypto.randomUUID():('xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,c=>{const r=Math.random()*16|0;return(c==='x'?r:(r&3|8)).toString(16)}))).replace(/[^a-f0-9-]/gi,'');localStorage.setItem('denius_device_id',device)}
let tables=[],selected=null,state=null,timer=null,lastPick='',tt;
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const beads=a=>(a||[]).slice(-10).map(x=>`<i class="bead ${esc(x)}">${esc(x)}</i>`).join('');
function toast(m,bad=true){const t=$('toast');t.textContent=m;t.className='toast show'+(bad?' bad':'');clearTimeout(tt);tt=setTimeout(()=>t.className='toast',4200)}
function setOnline(s,good=true){$('online').className='pill'+(good?'':' off');$('online').lastElementChild.textContent=s}
async function call(action,body={}){const r=await fetch(API+action,{method:'POST',headers:{'Content-Type':'application/json','X-Denius-Device':device},body:JSON.stringify({...body,csrf:CSRF}),cache:'no-store'});const j=await r.json();if(!r.ok||!j.ok)throw new Error(j.error||'Có lỗi xảy ra');return j}
function renderTables(){$('tableCount').textContent=tables.length+' bàn';$('tables').innerHTML=tables.length?tables.map((t,i)=>`<div class="row ${selected&&selected.id===t.id?'best':''}"><div class="rank">${i+1}</div><div><strong>Bàn ${esc(t.id)}</strong><div class="road">${beads(t.recent)}</div><div class="tag ${t.analysis.usable?'good':''}">${esc(t.analysis.label)} · ${esc(t.analysis.detail)}</div></div><div class="ring" style="--v:${Math.max(0,Math.min(100,Number(t.analysis.score)||0))}"><span>${Number(t.analysis.score).toFixed(0)}</span></div></div>`).join(''):'<div class="muted">API chưa có dữ liệu bàn. Nhấn Cập nhật để thử lại.</div>'}
function setChip(pick){const b=$('ball');b.firstElementChild.textContent=pick||'·';b.className='chip '+(pick||'');if(pick&&pick!==lastPick){b.classList.add('pop');b.addEventListener('animationend',()=>b.classList.remove('pop'),{once:true})}lastPick=pick||''}
function renderState(){if(!state)return;const s=state.session,used=state.used||0;
$('used').textContent=used+'/'+LIMIT;$('quota').textContent=used+'/'+LIMIT+' lượt hôm nay';$('pips').innerHTML=Array.from({length:LIMIT},(_,i)=>`<i class="${i<used?'on':''}"></i>`).join('');
$('selected').textContent=s?'Bàn '+s.table_id:(selected?'Bàn '+selected.id:'Chưa có bàn');$('wins').textContent=(s?.wins||0)+'/'+TARGET;$('hands').textContent=s?.hands||0;
const active=!!(s&&!s.finished);$('ready').disabled=active||!selected;$('stop').disabled=!active;$('receive').disabled=active||used>=LIMIT;
if(s){const p=s.pending?.pick||'';setChip(p);$('pick').textContent=s.finished?'Đã dừng':(s.pending?(p==='B'?'Cái · Banker':'Con · Player'):'Đang quan sát');$('reason').textContent=s.finished?(s.reason||'Phiên đã kết thúc'):(s.pending?.reason||'Đang chờ dữ liệu mới từ bàn.');$('road').innerHTML=beads(s.last_seq)||'<span class="muted">Chưa có dữ liệu</span>'}
else{setChip('');$('pick').textContent=selected?'Đã chọn bàn':'Chưa sẵn sàng';$('reason').textContent=selected?selected.analysis.detail:'Nhấn Nhận bàn để hệ thống phân tích và chọn bàn tốt nhất.';$('road').innerHTML=selected?beads(selected.recent):'<span class="muted">10 kết quả gần nhất sẽ hiện ở đây</span>'}
$('history').innerHTML=(state.history||[]).slice().reverse().map(x=>{const status=x.status||x.event||'';const cls=status==='ĐÚNG'?'ok':status==='SAI'?'bad':status==='HÒA'?'draw':'info';return `<div class="item"><time>${new Date(x.at*1000).toLocaleTimeString('vi-VN',{hour:'2-digit',minute:'2-digit'})}</time><span><b>Bàn ${esc(x.table)}</b>${x.hand?' · Tay '+esc(x.hand)+' · '+esc(x.pick||'')+' → '+esc(x.result||''):''}</span><span class="st ${cls}">${esc(status)}</span></div>`}).join('')||'<div class="muted">Chưa có lịch sử.</div>';
const remain=state.last_start?Math.max(0,COOLDOWN-(Math.floor(Date.now()/1000)-state.last_start)):0;$('cooldown').textContent=remain>0?`Hồi chiêu còn ${Math.ceil(remain/60)} phút.`:`Sẵn sàng cho lượt mới (cách nhau ${COOLDOWN/60} phút).`}
async function loadTables(){setOnline('Đang tải');$('reload').disabled=true;try{const j=await call('tables');tables=j.tables||[];renderTables();setOnline('Đã cập nhật')}catch(e){setOnline('Lỗi API',false);toast(e.message)}finally{$('reload').disabled=false}}
async function loadState(){try{const j=await call('status');state=j.state;renderState();setOnline('Đang theo dõi');if(state.session?.finished&&timer){clearInterval(timer);timer=null}}catch(e){setOnline('Mất kết nối',false);toast(e.message)}}
$('receive').onclick=async()=>{$('receive').disabled=true;try{await loadTables();const usable=tables.filter(t=>t.analysis.usable).sort((a,b)=>b.analysis.score-a.analysis.score);if(!usable.length)throw new Error('Chưa có bàn đủ điều kiện dữ liệu. Không chọn bàn ngẫu nhiên.');selected=usable[0];renderTables();$('selected').textContent='Bàn '+selected.id;$('pick').textContent='Đã chọn bàn';$('reason').textContent=selected.analysis.detail+' · Chất lượng '+selected.analysis.score+'/100. Nhấn Sẵn sàng để bắt đầu.';$('road').innerHTML=beads(selected.recent);$('ready').disabled=false}catch(e){toast(e.message)}finally{if(state)renderState();else $('receive').disabled=false}};
$('reload').onclick=loadTables;
$('ready').onclick=async()=>{if(!selected)return;try{const j=await call('start',{table_id:selected.id});state=j.state;renderState();if(!timer)timer=setInterval(loadState,<?=POLL_SECONDS?>);await loadState();toast('Đã bắt đầu phiên.',false)}catch(e){toast(e.message)}};
$('stop').onclick=async()=>{if(!confirm('Bạn muốn dừng phiên hiện tại?'))return;try{const j=await call('stop');state=j.state;renderState();if(timer){clearInterval(timer);timer=null}}catch(e){toast(e.message)}};
loadTables();loadState();setInterval(()=>{if(!document.hidden)loadState()},<?=POLL_SECONDS?>);setInterval(()=>{if(state)renderState()},30000);document.addEventListener('visibilitychange',()=>{if(!document.hidden){loadTables();loadState()}});
})();
</script></body></html>
