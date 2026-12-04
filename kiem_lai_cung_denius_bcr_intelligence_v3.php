<?php
declare(strict_types=1);
/**
 * KIẾM LÃI CÙNG DENIUS — single-file PHP application
 * Configure BCR_API_URL, BCR_DATA_DIR, BCR_HISTORY_ORDER (asc/desc) and optionally IPQS_API_KEY.
 * Persistent storage is server-side JSON with flock; use a Render persistent disk for durability.
 */
const APP_NAME = 'Kiếm Lãi Cùng Denius — BCR Intelligence V3';
const DEFAULT_API = 'https://bcrsexy.onrender.com/api/baccarat/';
const POLL_SECONDS = 2500;
const ENGINE_VERSION = '3.0.0';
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
    if (is_array($v)) {
        foreach (['result','ket_qua','winner','outcome','side','value','name'] as $k) {
            if (array_key_exists($k,$v) && !is_array($v[$k])) { $v=$v[$k]; break; }
        }
    }
    if (!is_scalar($v)) return '';
    $s=trim((string)$v);
    if (function_exists('mb_strtolower')) $s=mb_strtolower($s,'UTF-8'); else $s=strtolower($s);
    $s=preg_replace('/[\s._-]+/u','',$s);
    if (in_array($s,['b','banker','bank','庄','庄家'],true)) return 'B';
    if (in_array($s,['p','player','play','闲','闲家'],true)) return 'P';
    if (in_array($s,['t','tie','draw','hoa','hòa','和'],true)) return 'T';
    return '';
}
function extractSeq($v): array {
    if (is_array($v)) {
        $single=normalizeResult($v);
        if ($single!=='') return [$single];
        $out=[];
        foreach($v as $x){
            $r=normalizeResult($x);
            if($r!==''){$out[]=$r;continue;}
            if(is_string($x) && preg_match('/^[BPT]+$/i',trim($x))) { foreach(str_split(strtoupper(trim($x))) as $c)$out[]=$c; }
        }
        return $out;
    }
    if (!is_string($v)) return [];
    $s=trim($v); if($s==='')return [];
    // The supplied BCR API uses compact strings such as "BBBPBPT"; parse each symbol, not the whole string as one token.
    if (preg_match('/^[BPT]+$/i',$s)) return str_split(strtoupper($s));
    $parts=preg_split('/[\s,;|>\[\]{}()"\']+/u',$s,-1,PREG_SPLIT_NO_EMPTY);
    $out=[];
    foreach($parts as $part){
        if(preg_match('/^[BPT]+$/i',$part)){foreach(str_split(strtoupper($part)) as $c)$out[]=$c;continue;}
        $r=normalizeResult($part);if($r!=='')$out[]=$r;
    }
    return $out;
}
function normalizeHistorySequence($v): array {
    $order=strtolower(trim((string)(getenv('BCR_HISTORY_ORDER') ?: 'asc')));
    if(is_array($v) && array_is_list($v) && $v && is_array($v[0]??null)){
        $rows=$v;$timeKey=null;
        foreach(['timestamp','time','at','createdAt','updatedAt','hand_time','date'] as $k){
            $all=true;foreach($rows as $row){if(!is_array($row)||!array_key_exists($k,$row)){$all=false;break;}}
            if($all){$timeKey=$k;break;}
        }
        if($timeKey!==null){usort($rows,function($a,$b)use($timeKey){$ta=$a[$timeKey];$tb=$b[$timeKey];
            $na=is_numeric($ta)?(float)$ta:(strtotime((string)$ta)?:0);$nb=is_numeric($tb)?(float)$tb:(strtotime((string)$tb)?:0);return $na<=>$nb;});
            return extractSeq($rows);
        }
    }
    $seq=extractSeq($v);
    if($order==='desc')$seq=array_reverse($seq);
    return $seq;
}
function normalizeTables(array $j): array {
    if (array_key_exists('success',$j) && $j['success']!==true) throw new RuntimeException('API báo success=false');
    $rows=$j;
    foreach(['data','tables','result','results','items','list','bans','response'] as $k) if(isset($j[$k]) && is_array($j[$k])) {$rows=$j[$k];break;}
    if (isset($rows['data']) && is_array($rows['data'])) $rows=$rows['data'];
    if (!is_array($rows)) throw new RuntimeException('API thiếu mảng data bàn');
    $out=[];
    foreach($rows as $key=>$o){
        if (!is_array($o)) continue;
        $id=$o['table']??$o['ban']??$o['tableId']??$o['table_id']??$o['tableName']??$o['id']??$o['name']??(is_string($key)?$key:null);
        if ($id===null || trim((string)$id)==='') continue;
        $seqValue=$o['result']??$o['history']??$o['histories']??$o['results']??$o['ket_qua']??$o['kq']??$o['road']??$o['cau']??$o['shoe']??$o['rounds']??[];
        $seq=normalizeHistorySequence($seqValue);
        if (!$seq && isset($o['data']) && is_array($o['data'])) $seq=normalizeHistorySequence($o['data']);
        if (!$seq && array_is_list($o)) $seq=normalizeHistorySequence($o);
        if (!$seq) continue;
        $out[]=['id'=>(string)$id,'seq'=>$seq,'shoe_id'=>(string)($o['shoeId']??$o['shoe_id']??''),'round'=>(string)($o['round']??''),'identity_verified'=>!empty($o['shoeId']??$o['shoe_id']??''),'updated'=>$o['time']??$o['updatedAt']??$o['timestamp']??($j['lastUpdate']??null)];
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
function buildRoadColumns(array $seq): array {
    // Big Road's logical columns: one column per uninterrupted Banker/Player run. Ties do not create a column or change side.
    $cols=[];$last='';
    foreach($seq as $v){if($v==='T')continue;if($v!=='B'&&$v!=='P')continue;
        if(!$cols || $v!==$last)$cols[]=['side'=>$v,'length'=>1];else $cols[count($cols)-1]['length']++;
        $last=$v;
    }
    return $cols;
}
function buildDerivedRoad(array $cols,int $offset): array {
    $marks=[];$count=count($cols);
    foreach($cols as $c=>$col){
        for($r=0;$r<$col['length'];$r++){
            $color=null;
            if($r===0){
                // A new Big Road column compares the two prior columns separated by the road offset.
                if($c >= $offset+1){$a=$cols[$c-1]['length'];$b=$cols[$c-$offset-1]['length'];$color=($a===$b)?'R':'B';}
            } else {
                // A continuing Big Road column compares occupancy at row r and row r-1 in the offset column.
                if($c >= $offset){$target=$c-$offset;$here=($r < $cols[$target]['length']);$above=(($r-1) < $cols[$target]['length']);$color=($here===$above)?'R':'B';}
            }
            if($color!==null)$marks[]=$color;
        }
    }
    $red=count(array_filter($marks,fn($x)=>$x==='R'));$blue=count($marks)-$red;$tail='';$tailN=0;
    if($marks){$tail=end($marks);for($i=count($marks)-1;$i>=0&&$marks[$i]===$tail;$i--)$tailN++;}
    return ['marks'=>$marks,'red'=>$red,'blue'=>$blue,'total'=>count($marks),'last'=>$tail,'tail'=>$tailN,'ratio'=>$marks?$red/count($marks):null];
}
function roadStats(array $s): array {
    $q=array_values(array_filter($s,fn($x)=>$x!=='T'));$runs=runsOf($q);$n=count($q);$last=array_slice($q,-20);$m=count($last);
    $switch=0;for($i=1;$i<$m;$i++)if($last[$i]!==$last[$i-1])$switch++;
    $flip=$switch/max(1,$m-1);$tail=end($runs)?:['v'=>'','n'=>0];
    $b=count(array_filter($last,fn($x)=>$x==='B'));$p=$m-$b;$entropy=entropyOf($last);
    $prev=array_slice($q,-40,20);$prevB=count(array_filter($prev,fn($x)=>$x==='B'));$prevN=count($prev);$prevDominance=$prevN?($prevB/$prevN):.5;
    $recentDominance=$m?$b/$m:.5;$maxRun=$runs?max(array_column($runs,'n')):0;
    $regime='MIXED';
    if($n<20)$regime='TRANSITION';
    elseif($tail['n']>=4 || ($maxRun>=6 && $flip<.48))$regime='STREAK';
    elseif($flip>=.72)$regime='ALTERNATING';
    elseif(($prevDominance>=.62&&$recentDominance<=.38)||($prevDominance<=.38&&$recentDominance>=.62))$regime='REVERSAL';
    elseif(max($recentDominance,1-$recentDominance)>=.65 && $flip<.62)$regime='TREND';
    elseif(abs($recentDominance-.5)<=.08 && $flip>=.32 && $flip<=.68)$regime='STABLE';
    elseif($entropy>=.97 && $flip>=.42 && $flip<=.68)$regime='CHAOTIC';
    $cols=buildRoadColumns($s);$eye=buildDerivedRoad($cols,1);$small=buildDerivedRoad($cols,2);$roach=buildDerivedRoad($cols,3);
    return ['regime'=>$regime,'tail'=>$tail,'flip'=>$flip,'b'=>$b,'p'=>$p,'runs'=>$runs,'columns'=>$cols,'big_columns'=>count($cols),'big_eye'=>$eye,'small_road'=>$small,'cockroach'=>$roach,'entropy'=>$entropy,'max_run'=>$maxRun,'dominance'=>$recentDominance];
}
function modelForecast(array $s): array {
    $q=array_values(array_filter($s,fn($x)=>$x!=='T'));$n=count($q);
    if($n<40)return ['pick'=>'WAIT','reason'=>'Cần ít nhất 40 kết quả Banker/Player đã xác thực.','probability'=>null,'support'=>0,'agreement'=>0,'edge'=>0];
    $windows=[];foreach([40,80,120] as $w){if($n>=$w)$windows[]=$w;}if(!$windows)$windows=[$n];
    $estimates=[];$supportTotal=0;$agreeB=0;$agreeP=0;
    foreach($windows as $window){$sample=array_slice($q,-$window);$sn=count($sample);$base=(count(array_filter($sample,fn($x)=>$x==='B'))+1)/($sn+2);
        foreach([1,2,3,4] as $k){if($sn<($k+12))continue;$pattern=implode('',array_slice($sample,-$k));$b=0;$p=0;$weightedN=0.0;$weightedB=0.0;
            for($i=$k;$i<$sn;$i++)if(implode('',array_slice($sample,$i-$k,$k))===$pattern){$age=$sn-1-$i;$rw=pow(.985,$age);$weightedN+=$rw;if($sample[$i]==='B')$weightedB+=$rw;}
            if($weightedN<4.0)continue;$prob=($weightedB+4*$base)/($weightedN+4);$reliability=min(1,$weightedN/12);$weight=sqrt($weightedN)*$reliability/(1+($window/120));
            $estimates[]=['p'=>$prob,'weight'=>$weight,'n'=>$weightedN,'k'=>$k,'window'=>$window];$supportTotal+=$weightedN;
        }
    }
    if(!$estimates)return ['pick'=>'WAIT','reason'=>'Không có mẫu chuyển tiếp tương đồng đủ hỗ trợ.','probability'=>null,'support'=>0,'agreement'=>0,'edge'=>0];
    $sum=0;$weights=0;$strongB=0;$strongP=0;
    foreach($estimates as $e){$sum+=$e['p']*$e['weight'];$weights+=$e['weight'];if($e['p']>=.54)$strongB++;if($e['p']<=.46)$strongP++;}
    $prob=$weights?$sum/$weights:.5;$edge=abs($prob-.5);$agreement=max($strongB,$strongP)/count($estimates);$support=count($estimates);
    $pick='WAIT';$reason='Các mô hình ngắn hạn chưa đồng thuận đủ mạnh; ưu tiên quan sát.';
    if($support>=3 && $agreement>=.70 && $edge>=.065){$pick=$prob>.5?'B':'P';$reason='Tín hiệu tần suất chuyển tiếp có làm trơn và kiểm tra đồng thuận nhiều độ dài chuỗi; đây là thống kê lịch sử, không phải xác suất thắng đã hiệu chuẩn.';}
    return ['pick'=>$pick,'reason'=>$reason,'probability'=>round($prob*100,1),'support'=>round($supportTotal,1),'agreement'=>round($agreement*100,1),'edge'=>round($edge*100,1),'models'=>$support];
}
function walkForwardStats(array $s): array {
    $q=array_values(array_filter($s,fn($x)=>$x!=='T'));$n=count($q);
    if($n<60)return ['signals'=>0,'hits'=>0,'accuracy'=>null,'baseline'=>null,'tested'=>0,'label'=>'Chưa đủ mẫu walk-forward (cần 60+)'];
    $start=max(40,$n-50);$signals=0;$hits=0;$baseN=0;$baseHits=0;
    for($i=$start;$i<$n;$i++){
        $past=array_slice($q,0,$i);$actual=$q[$i];$pred=modelForecast($past);
        if($pred['pick']!=='WAIT'){$signals++;if($pred['pick']===$actual)$hits++;}
        $w=array_slice($past,-20);$b=count(array_filter($w,fn($x)=>$x==='B'));$p=count($w)-$b;
        if($b!==$p){$baseN++;$basePick=$b>$p?'B':'P';if($basePick===$actual)$baseHits++;}
    }
    $acc=$signals?round($hits/$signals*100,1):null;$base=$baseN?round($baseHits/$baseN*100,1):null;
    return ['signals'=>$signals,'hits'=>$hits,'accuracy'=>$acc,'baseline'=>$base,'tested'=>$n-$start,'label'=>$signals>=15?'Đã có mẫu kiểm định thời gian':'Ít tín hiệu kiểm định, chưa thể kết luận'];
}
function strategyBenchmarks(array $s): array {
    $q=array_values(array_filter($s,fn($x)=>$x!=='T'));$n=count($q);
    $defs=['LB1 Opp'=>'lb1opp','LB1 Rep'=>'lb1rep','LB6 Rep'=>'lb6rep','LB6 Opp'=>'lb6opp','All Banker'=>'banker','All Player'=>'player','Majority 5'=>'majority5'];
    $out=[];
    foreach($defs as $name=>$kind){$tested=0;$hits=0;$start=($kind==='lb6rep'||$kind==='lb6opp')?6:(($kind==='majority5')?5:1);
        for($i=$start;$i<$n;$i++){$pick='';
            if($kind==='lb1opp')$pick=$q[$i-1]==='B'?'P':'B';
            elseif($kind==='lb1rep')$pick=$q[$i-1];
            elseif($kind==='lb6rep')$pick=$q[$i-6];
            elseif($kind==='lb6opp')$pick=$q[$i-6]==='B'?'P':'B';
            elseif($kind==='banker')$pick='B';
            elseif($kind==='player')$pick='P';
            elseif($kind==='majority5'){$w=array_slice($q,$i-5,5);$b=count(array_filter($w,fn($x)=>$x==='B'));$pick=$b>2?'B':'P';}
            if($pick==='')continue;$tested++;if($pick===$q[$i])$hits++;
        }
        $out[$name]=['tested'=>$tested,'hits'=>$hits,'accuracy'=>$tested?round($hits/$tested*100,1):null];
    }
    return $out;
}
function analyzeTable(array $s): array {
    $q=array_values(array_filter($s,fn($x)=>$x!=='T'));$n=count($q);$total=count($s);
    $rs=roadStats($s);$tieCount=$total-$n;$tieRatio=$total?$tieCount/$total:0;
    $wf=walkForwardStats($q);$forecast=modelForecast($q);$bench=strategyBenchmarks($q);
    $last=array_slice($q,-12);$lastB=count(array_filter($last,fn($x)=>$x==='B'));$lastP=count($last)-$lastB;
    $sample=min(1,$n/80);$roadCoverage=min(1,$rs['big_eye']['total']+$rs['small_road']['total']+$rs['cockroach']['total']>0?($rs['big_eye']['total']+$rs['small_road']['total']+$rs['cockroach']['total'])/45:0);
    $quality=100*(.42*$sample+.20*(1-min(1,abs($rs['flip']-.5)*1.8))+.15*(1-min(1,$tieRatio*3))+.13*$roadCoverage+.10*min(1,$n/40));
    $label=$n<20?'Thiếu dữ liệu':($quality>=72?'Mẫu tương đối đầy đủ':($quality>=55?'Có thể theo dõi':'Dữ liệu hạn chế / nhiễu'));
    $shape='Trạng thái '.$rs['regime'].' · '.($rs['tail']['n']>=3?'Bệt '.$rs['tail']['v'].$rs['tail']['n']:($rs['flip']>=.72?'Luân phiên cao':'Hỗn hợp'));
    $wfText=$wf['signals']>=15?' · WF '.$wf['hits'].'/'.$wf['signals'].' ('.$wf['accuracy'].'%)':' · WF chưa đủ mẫu';
    $detail=$shape.' · '.$n.' ván không hòa / '.$total.' tổng · hòa '.round($tieRatio*100,1).'%'.$wfText;
    return ['score'=>round($quality,1),'label'=>$label,'detail'=>$detail,'usable'=>$n>=40 && $forecast['pick']!=='WAIT' && !in_array($rs['regime'],['CHAOTIC','TRANSITION'],true),'signal'=>$forecast['pick'],'confidence'=>$forecast['pick']==='WAIT'?0:round(min(70,50+$forecast['edge']*1.4+$forecast['agreement']*.08),1),'regime'=>$rs['regime'],'stats'=>['samples'=>$n,'total'=>$total,'chop'=>round($rs['flip'],3),'tie'=>round($tieRatio,3),'entropy'=>round($rs['entropy'],3),'max_run'=>$rs['max_run'],'big_columns'=>$rs['big_columns'],'big_eye'=>$rs['big_eye'],'small_road'=>$rs['small_road'],'cockroach'=>$rs['cockroach'],'walk_forward'=>$wf,'strategy_benchmarks'=>$bench,'forecast'=>$forecast,'reference'=>['banker_win'=>45.8597,'player_win'=>44.6247,'tie'=>9.5156,'banker_house_edge'=>1.0579,'player_house_edge'=>1.2351,'tie_house_edge_8to1'=>14.3596],'recent_b'=> $lastB,'recent_p'=>$lastP]];
}
function predictNext(array $s): array {
    $q=array_values(array_filter($s,fn($x)=>$x!=='T'));$n=count($q);$rs=roadStats($s);$forecast=modelForecast($q);$wf=walkForwardStats($q);
    if($n<40)return ['pick'=>'WAIT','reason'=>'Cần tối thiểu 40 kết quả Banker/Player; dữ liệu hiện tại chưa đủ.','confidence'=>0,'model_probability'=>null,'support'=>0,'regime'=>$rs['regime']];
    if(in_array($rs['regime'],['CHAOTIC','TRANSITION'],true))return ['pick'=>'WAIT','reason'=>'Trạng thái '.$rs['regime'].': bộ lọc chống nhiễu đang khóa tín hiệu.','confidence'=>0,'model_probability'=>$forecast['probability'],'support'=>$forecast['support'],'regime'=>$rs['regime']];
    if($forecast['pick']==='WAIT')return ['pick'=>'WAIT','reason'=>$forecast['reason'],'confidence'=>0,'model_probability'=>$forecast['probability'],'support'=>$forecast['support'],'regime'=>$rs['regime']];
    if($n>=60 && $wf['signals']>=15 && $wf['accuracy']!==null && $wf['baseline']!==null && $wf['accuracy']<$wf['baseline']-5)
        return ['pick'=>'WAIT','reason'=>'Kiểm định walk-forward gần đây kém hơn baseline; hệ thống tạm khóa tín hiệu để tránh overfit.','confidence'=>0,'model_probability'=>$forecast['probability'],'support'=>$forecast['support'],'regime'=>$rs['regime'],'walk_forward'=>$wf];
    $pick=$forecast['pick'];
    return ['pick'=>$pick,'reason'=>$forecast['reason'].' Trạng thái: '.$rs['regime'].'. WF: '.($wf['signals']>=15?($wf['hits'].'/'.$wf['signals'].'; baseline '.$wf['baseline'].'%'):'chưa đủ mẫu').'.','confidence'=>min(70,round(50+$forecast['edge']*1.4+$forecast['agreement']*.08,1)),'model_probability'=>$forecast['probability'],'support'=>$forecast['support'],'agreement'=>$forecast['agreement'],'regime'=>$rs['regime'],'walk_forward'=>$wf];
}
function sequenceDelta(array $old,array $new): array {
    if($old===$new)return ['mode'=>'same','delta'=>[]];
    // Normal API mode is chronological oldest -> newest. Supports both full history and rolling windows.
    if(count($new)>=count($old) && array_slice($new,0,count($old))===$old)
        return ['mode'=>'append','delta'=>array_slice($new,count($old))];
    $max=min(count($old),count($new));
    for($k=$max;$k>=min(3,$max);$k--){if(array_slice($old,-$k)===array_slice($new,0,$k))return ['mode'=>'overlap','delta'=>array_slice($new,$k)];}
    return ['mode'=>'reset','delta'=>[]];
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
            try{$tables=fetchApi();$rank=[];foreach($tables as $t){$a=analyzeTable($t['seq']);$rank[]=['id'=>$t['id'],'count'=>count($t['seq']),'recent'=>array_slice($t['seq'],-10),'shoe_id'=>$t['shoe_id']??'','round'=>$t['round']??'','updated'=>$t['updated']??null,'identity_verified'=>$t['identity_verified']??false,'analysis'=>$a];}
                usort($rank,fn($a,$b)=>$b['analysis']['score']<=>$a['analysis']['score']);jsonOut(['ok'=>true,'tables'=>$rank,'vpn'=>$vpn,'server_time'=>time()]);
            }catch(Throwable $e){jsonOut(['ok'=>false,'error'=>$e->getMessage()],502);}
        }
        $db=readStore($storeFile);$st=getDeviceState($db,$did);$today=date('Y-m-d');
        if($st['day']!==$today){$st['day']=$today;$st['used']=0;}
        if($action==='start'){
            if($st['session'] && empty($st['session']['finished']))jsonOut(['ok'=>false,'error'=>'Bạn đang có một phiên chưa kết thúc.'],409);
            $tableId=trim((string)($body['table_id']??''));if($tableId==='')jsonOut(['ok'=>false,'error'=>'Chưa chọn bàn.'],400);
            try{$tables=fetchApi();$found=null;foreach($tables as $t)if($t['id']===$tableId){$found=$t;break;}if(!$found)jsonOut(['ok'=>false,'error'=>'Bàn không còn trong API. Hãy nhận bàn lại.'],409);
                $initial=predictNext($found['seq']);
                $st['session']=['id'=>bin2hex(random_bytes(8)),'table_id'=>$tableId,'base_seq'=>$found['seq'],'last_seq'=>$found['seq'],'shoe_id'=>$found['shoe_id']??'','round'=>$found['round']??'','identity_verified'=>!empty($found['shoe_id']),'pending'=>($initial['pick']!=='WAIT'?['pick'=>$initial['pick'],'reason'=>$initial['reason'],'confidence'=>$initial['confidence'],'model_probability'=>$initial['model_probability']??null,'base_count'=>count($found['seq'])]:null),'wins'=>0,'hands'=>0,'finished'=>false,'started'=>time(),'reason'=>''];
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
                    if($found){$seq=$found['seq'];$base=$st['session']['last_seq'];$oldShoe=(string)($st['session']['shoe_id']??'');$newShoe=(string)($found['shoe_id']??'');if($oldShoe!==$newShoe && ($oldShoe!=='' || $newShoe!=='')){$st['session']['finished']=true;$st['session']['reason']='API chuyển shoeId; đã dừng phiên để không trộn hai shoe.';$delta=['mode'=>'reset','delta'=>[]];}else{$delta=sequenceDelta($base,$seq);}
                        if($delta['mode']==='append' || $delta['mode']==='overlap'){
                            $progress=$base;
                            foreach($delta['delta'] as $result){$sess=&$st['session'];
                                if($result==='T'){
                                    // Tie is recorded but does not settle Banker/Player prediction.
                                    $st['history'][]=['at'=>time(),'table'=>$sid,'hand'=>$sess['hands'],'pick'=>$sess['pending']['pick']??'—','result'=>'T','status'=>'HÒA','wins'=>$sess['wins']];
                                } else {
                                    if($sess['pending']){$pick=$sess['pending']['pick'];$win=($result===$pick);$sess['hands']++;if($win)$sess['wins']++;
                                        $st['history'][]=['at'=>time(),'table'=>$sid,'hand'=>$sess['hands'],'pick'=>$pick,'result'=>$result,'status'=>$win?'ĐÚNG':'SAI','wins'=>$sess['wins']];$sess['pending']=null;
                                    }
                                    $progress[]=$result;
                                    if($sess['wins']>=WIN_TARGET){$sess['finished']=true;$sess['reason']='Đạt đủ 5 dự đoán đúng';}
                                    if(!$sess['finished']){$pred=predictNext($progress);if($pred['pick']!=='WAIT')$sess['pending']=['pick'=>$pred['pick'],'reason'=>$pred['reason'],'confidence'=>$pred['confidence'],'model_probability'=>$pred['model_probability']??null,'base_count'=>count($progress)];}
                                }
                                unset($sess);
                            }
                            $st['session']['last_seq']=$seq;$st['session']['shoe_id']=$newShoe;$st['session']['round']=(string)($found['round']??'');
                        } elseif($delta['mode']==='reset') {
                            $st['session']['last_seq']=$seq;
                            $st['session']['finished']=true;$st['session']['reason']='API đã đổi/reset lịch sử hoặc đổi shoe; đã dừng để tránh chấm nhầm. Hãy nhận bàn lại.';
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
:root{--bg:#080914;--panel:#111426;--panel2:#171b31;--line:#ffffff17;--txt:#f4f5ff;--muted:#9298b5;--gold:#f7c76b;--violet:#9b7bff;--cyan:#48e0e5;--red:#ff647c;--blue:#5c9cff;--green:#42d6a0}
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
html{background:var(--bg)}body{margin:0;min-height:100vh;color:var(--txt);font:14px/1.55 "Be Vietnam Pro",system-ui,sans-serif;background:radial-gradient(ellipse at 50% -15%,#43318a88,transparent 55%),radial-gradient(ellipse at 100% 40%,#143c5966,transparent 42%),var(--bg)}
.wrap{max-width:620px;margin:auto;padding:calc(18px + env(safe-area-inset-top)) 14px calc(36px + env(safe-area-inset-bottom))}
button{font:inherit;cursor:pointer}:focus-visible{outline:2px solid var(--cyan);outline-offset:3px}
.top{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:3px 2px 18px}
.brand{display:flex;align-items:center;gap:11px;min-width:0}.mono{width:46px;height:46px;flex:none;display:grid;place-items:center;border-radius:16px;font:900 25px Georgia;color:white;background:linear-gradient(140deg,#a78bff,#5d4acb 55%,#24204c);box-shadow:0 7px 24px #8064ff55,inset 0 1px #ffffff77}
h1{margin:0;font-size:18px;line-height:1.2;font-weight:800;letter-spacing:-.4px;background:linear-gradient(90deg,#fff,#b9aaff 65%,#65e8ed);color:transparent;background-clip:text}
.sub{font-size:11px;color:var(--muted);margin-top:4px;letter-spacing:.2px}
.pill,.live-mark{display:flex;align-items:center;gap:7px;padding:7px 10px;border-radius:99px;border:1px solid #49d6ad44;background:#15352f;color:#80f0c5;font-size:10px;font-weight:800;white-space:nowrap;letter-spacing:.5px}
.pill i,.live-mark i{width:7px;height:7px;border-radius:50%;background:#53edb3;box-shadow:0 0 0 4px #53edb322;animation:pulse 1.5s infinite}
.pill.off{color:#ff9aa9;border-color:#ff647c55;background:#3b1d2b}.pill.off i{background:var(--red)}
@keyframes pulse{50%{opacity:.45;box-shadow:0 0 0 7px #53edb300}}
.quota{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:13px 15px;margin-bottom:14px;border:1px solid #9b7bff35;border-radius:17px;background:linear-gradient(110deg,#211b40,#111b32);box-shadow:0 8px 28px #0003}
.quota b{font-size:13px}.muted{display:block;color:var(--muted);font-size:11px;margin-top:3px}.live-mark{color:#9cefe1;background:#123a3a;border-color:#48e0e555}
.table{position:relative;overflow:hidden;margin-bottom:14px;padding:22px 16px 17px;border-radius:25px;text-align:center;border:1px solid #a48bff55;background:radial-gradient(ellipse at 50% 0,#29234d,#15182c 56%,#101323);box-shadow:0 20px 55px #0007,inset 0 1px #ffffff18}
.table:before{content:"";position:absolute;inset:0;pointer-events:none;background:linear-gradient(125deg,#ffffff08,transparent 35%,#8e75ff0b 70%,transparent)}
.where{position:relative;font-size:13px;font-weight:700;color:#c7b9ff;letter-spacing:.3px}
.chip{--c:#453a77;--c2:#1a1937;position:relative;width:124px;height:124px;margin:13px auto 11px;border-radius:50%;display:grid;place-items:center;font:900 48px Georgia;color:white;background:radial-gradient(circle,var(--c2) 0 54%,var(--c) 55% 100%);box-shadow:0 12px 32px #0009,0 0 30px #9477ff30,inset 0 0 0 2px #ffffff24}
.chip:before{content:"";position:absolute;inset:0;border-radius:50%;background:repeating-conic-gradient(#ffffffbb 0 11deg,transparent 11deg 30deg);-webkit-mask:radial-gradient(circle,transparent 72%,#000 73% 93%,transparent 94%);mask:radial-gradient(circle,transparent 72%,#000 73% 93%,transparent 94%)}
.chip:after{content:"";position:absolute;inset:18px;border-radius:50%;border:1px dashed #ffffff55}.chip span{position:relative;z-index:1}
.chip.B{--c:#a83255;--c2:#43182f}.chip.P{--c:#286bb3;--c2:#142c58}.chip.pop{animation:pop .4s cubic-bezier(.2,1.4,.4,1)}
@keyframes pop{from{transform:scale(.72);opacity:.3}to{transform:none;opacity:1}}
.pick{font-size:24px;line-height:1.2;font-weight:900;letter-spacing:-.5px}.reason{max-width:410px;margin:7px auto 0;color:#b3b9d4;font-size:12px}
.road{display:flex;justify-content:center;gap:5px;flex-wrap:wrap;min-height:25px;margin:13px 0 3px}.bead{width:23px;height:23px;border-radius:50%;display:grid;place-items:center;font-size:10px;font-weight:800;color:#fff;background:var(--green)}.bead.B{background:var(--red)}.bead.P{background:var(--blue)}.bead.T{background:#25b98c}
.stats{display:grid;grid-template-columns:repeat(3,1fr);margin:15px 0 17px;border-block:1px solid var(--line)}
.stat{padding:11px 4px}.stat+.stat{border-left:1px solid var(--line)}.stat b{display:block;font-size:23px;font-weight:900;color:#d7ccff}.stat span{font-size:10px;color:var(--muted)}
.btn{min-height:47px;padding:0 15px;border-radius:14px;border:1px solid var(--line);background:#20243b;color:var(--txt);font-weight:800;font-size:13px;transition:transform .12s,filter .2s}
.btn:active:not(:disabled){transform:scale(.97)}.btn:disabled{opacity:.38;cursor:not-allowed}
.btn.gold{width:100%;border:0;color:#151027;background:linear-gradient(105deg,#b49aff,#7f72f3 52%,#55dce2);box-shadow:0 8px 24px #8971ff38}
.btn.go{background:linear-gradient(110deg,#39d5a2,#38bfc5);border:0;color:#071b20}.pair{display:grid;grid-template-columns:1.35fr 1fr;gap:9px;margin-top:9px}
.card{margin-bottom:14px;padding:15px;border:1px solid var(--line);border-radius:20px;background:linear-gradient(145deg,#171a2e,#101323);box-shadow:0 10px 30px #0003}
.head{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:12px}.head h2{margin:0;font-size:15px;font-weight:800;letter-spacing:-.2px}.link{min-height:34px;padding:0 11px;border-radius:11px;border:1px solid #9b7bff55;background:#272142;color:#d8ceff;font-size:11px;font-weight:700}.link:disabled{opacity:.4}
.list{display:grid;gap:8px}.row{display:grid;grid-template-columns:auto 1fr auto;align-items:center;gap:10px;padding:10px;border:1px solid var(--line);border-radius:14px;background:#0c1020}.row.best{border-color:#a48bff88;background:#211d3a;box-shadow:0 0 18px #8c70ff17}.rank{font-size:16px;font-weight:900;color:#bba9ff;width:20px;text-align:center}.row strong{font-size:12px}.row .tag{font-size:10px;color:var(--muted);margin-top:2px}.row .tag.good{color:#69e4b8}.row .road{justify-content:flex-start;margin:5px 0 3px;min-height:0;gap:4px}.row .bead{width:17px;height:17px;font-size:8px}
.ring{--v:0;width:43px;height:43px;border-radius:50%;display:grid;place-items:center;background:conic-gradient(#a48bff calc(var(--v)*1%),#ffffff13 0);position:relative;font-weight:800;font-size:12px;color:#e1d9ff}.ring:before{content:"";position:absolute;inset:4px;border-radius:50%;background:#111426}.ring span{position:relative}
.hist{display:grid;gap:7px}.item{display:grid;grid-template-columns:42px 1fr auto;align-items:center;gap:8px;padding:9px 10px;border-radius:12px;background:#0c1020;font-size:11px}.item time{font-size:10px;color:var(--muted)}.st{font-weight:800;font-size:10px;padding:3px 8px;border-radius:99px;border:1px solid currentColor}.ok{color:#64e4b5}.bad{color:#ff8196}.draw{color:var(--gold)}.info{color:var(--muted)}
.note{margin:7px 7px 0;text-align:center;font-size:10px;line-height:1.6;color:#8289a7}.foot{margin:18px 6px 0;text-align:center;font-size:10px;color:#626987}
.toast{position:fixed;left:50%;bottom:calc(18px + env(safe-area-inset-bottom));transform:translate(-50%,25px);width:max-content;max-width:92vw;padding:12px 15px;border-radius:13px;font-size:12px;background:#20243b;border:1px solid #a48bff;color:white;opacity:0;pointer-events:none;transition:.2s;z-index:9;box-shadow:0 10px 30px #0008}.toast.show{opacity:1;transform:translate(-50%,0)}.toast.bad{border-color:var(--red)}
@media(max-width:370px){.wrap{padding-inline:10px}.mono{width:41px;height:41px}h1{font-size:16px}.pill{font-size:9px;padding:6px 8px}.chip{width:112px;height:112px}}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
</style></head><body><main class="wrap">

<header class="top"><div class="brand"><div class="mono" aria-hidden="true">D</div><div><h1>Kiếm Lãi Cùng Denius</h1><div class="sub">Phân tích bàn Baccarat · @DENIUS09</div></div></div><div class="pill" id="online"><i></i><span>Đang kết nối</span></div></header>

<section class="quota" aria-label="Trạng thái hệ thống"><div><b id="quota">Không giới hạn lượt nhận bàn</b><span class="muted" id="cooldown">Tự động đồng bộ và chấm kết quả khi API có dữ liệu mới.</span></div><div class="live-mark"><i></i> LIVE</div></section>

<section class="table" aria-live="polite">
  <div class="where" id="selected">Chưa có bàn</div>
  <div class="chip" id="ball"><span>·</span></div>
  <div class="pick" id="pick">Chưa sẵn sàng</div>
  <div class="reason" id="reason">Nhấn Nhận bàn để hệ thống phân tích và chọn bàn tốt nhất.</div>
  <div class="road" id="road"><span class="muted">10 kết quả gần nhất sẽ hiện ở đây</span></div>
  <div class="stats"><div class="stat"><b id="wins">0/<?=WIN_TARGET?></b><span>Đúng mục tiêu</span></div><div class="stat"><b id="hands">0</b><span>Tay đã chấm</span></div><div class="stat"><b id="used">0</b><span>Phiên hôm nay</span></div></div>
  <button class="btn gold" id="receive">♠ Nhận bàn</button>
  <div class="pair"><button class="btn go" id="ready" disabled>✓ Sẵn sàng nhận lệnh</button><button class="btn" id="stop" disabled>Dừng phiên</button></div>
</section>
<p class="note" id="notice">Đây là công cụ thống kê và ghi nhận kết quả. Các road chỉ mô tả hình dạng lịch sử, không làm thay đổi xác suất ván kế tiếp. Mốc chuẩn 8 bộ bài: Banker 45,86%, Player 44,62%, Hòa 9,52%; house edge lần lượt 1,06%, 1,24%, 14,36% (Hòa trả 8:1). Khi thấy Chờ, bộ lọc đang từ chối tín hiệu. Chỉ chơi trong khả năng của bạn.</p>

<section class="card" style="margin-top:16px"><div class="head"><h2>Xếp hạng bàn</h2><div style="display:flex;align-items:center;gap:10px"><span class="muted" id="tableCount">-- bàn</span><button class="link" id="reload">↻ Cập nhật</button></div></div><div class="muted" style="margin-bottom:10px">Phân tích từng bàn độc lập: trạng thái, Big Eye Boy, Small Road, Cockroach Pig và kiểm định theo thời gian.</div><div class="list" id="tables"><div class="muted">Chưa tải dữ liệu bàn.</div></div></section>

<section class="card"><div class="head"><h2>Lịch sử phiên</h2><span class="muted">Mới nhất ở trên</span></div><div class="hist" id="history"><div class="muted">Chưa có lịch sử.</div></div></section>

<p class="foot">Kiếm Lãi Cùng Denius · BCR Intelligence V3 · API chuỗi mặc định cũ → mới (đổi bằng BCR_HISTORY_ORDER=desc nếu API trả mới → cũ) · shoeId trống: chưa xác minh ranh giới shoe · Admin @DENIUS09</p>
</main><div class="toast" id="toast" role="status" aria-live="assertive"></div>
<script>
(()=>{
'use strict';
const $=id=>document.getElementById(id),CSRF=<?=json_encode($csrf)?>,API='?api=',TARGET=<?=WIN_TARGET?>;
let device=localStorage.getItem('denius_device_id');
if(!device){device=(crypto.randomUUID?crypto.randomUUID():('xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g,c=>{const r=Math.random()*16|0;return(c==='x'?r:(r&3|8)).toString(16)}))).replace(/[^a-f0-9-]/gi,'');localStorage.setItem('denius_device_id',device)}
let tables=[],selected=null,state=null,statusBusy=false,tablesBusy=false,lastPick='',toastTimer=null,lastError='';
const esc=s=>String(s??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const beads=a=>(a||[]).slice(-10).map(x=>`<i class="bead ${esc(x)}">${esc(x)}</i>`).join('');
function toast(m,bad=true){const t=$('toast');t.textContent=m;t.className='toast show'+(bad?' bad':'');clearTimeout(toastTimer);toastTimer=setTimeout(()=>t.className='toast',4000)}
function setOnline(s,good=true){$('online').className='pill'+(good?'':' off');$('online').lastElementChild.textContent=s}
async function call(action,body={}){const r=await fetch(API+action,{signal:(typeof AbortSignal!=='undefined'&&AbortSignal.timeout?AbortSignal.timeout(22000):undefined),method:'POST',headers:{'Content-Type':'application/json','X-Denius-Device':device},body:JSON.stringify({...body,csrf:CSRF}),cache:'no-store',credentials:'same-origin'});let j;try{j=await r.json()}catch(_){throw new Error('Máy chủ trả về dữ liệu không phải JSON (HTTP '+r.status+')')}if(!r.ok||!j.ok)throw new Error(j.error||'Yêu cầu thất bại HTTP '+r.status);return j}
function renderTables(){
 $('tableCount').textContent=tables.length+' bàn';
 $('tables').innerHTML=tables.length?tables.map((t,i)=>`<div class="row ${selected&&selected.id===t.id?'best':''}"><div class="rank">${i+1}</div><div><strong>Bàn ${esc(t.id)}</strong><div class="road">${beads(t.recent)}</div><div class="tag ${t.analysis.usable?'good':''}">${esc(t.analysis.label)} · ${esc(t.analysis.detail)} · BEB ${t.analysis.stats?.big_eye?.red||0}/${t.analysis.stats?.big_eye?.blue||0} · SR ${t.analysis.stats?.small_road?.red||0}/${t.analysis.stats?.small_road?.blue||0} · CR ${t.analysis.stats?.cockroach?.red||0}/${t.analysis.stats?.cockroach?.blue||0} · LB1 Opp ${t.analysis.stats?.strategy_benchmarks?.['LB1 Opp']?.accuracy??'—'}% · LB6 Rep ${t.analysis.stats?.strategy_benchmarks?.['LB6 Rep']?.accuracy??'—'}% · ${t.identity_verified?'shoe đã có ID':'shoe chưa xác minh'}</div></div><div class="ring" style="--v:${Math.max(0,Math.min(100,Number(t.analysis.score)||0))}"><span>${Number(t.analysis.score).toFixed(0)}</span></div></div>`).join(''):'<div class="muted">API chưa có dữ liệu bàn. Hệ thống sẽ tự thử lại.</div>';
}
function setChip(pick){const b=$('ball');b.firstElementChild.textContent=pick||'·';b.className='chip '+(pick||'');if(pick&&pick!==lastPick){b.classList.add('pop');b.addEventListener('animationend',()=>b.classList.remove('pop'),{once:true})}lastPick=pick||''}
function renderState(){
 if(!state)return;const s=state.session,used=state.used||0,active=!!(s&&!s.finished);
 $('used').textContent=String(used);$('quota').textContent='Không giới hạn lượt nhận bàn';$('cooldown').textContent='Tự động cập nhật mỗi 2,5 giây · Tự chấm khi API có kết quả mới.';
 $('selected').textContent=s?'Bàn '+s.table_id:(selected?'Bàn '+selected.id:'Chưa có bàn');$('wins').textContent=(s?.wins||0)+'/'+TARGET;$('hands').textContent=s?.hands||0;
 $('ready').disabled=active||!selected;$('stop').disabled=!active;$('receive').disabled=active;
 if(s){const p=s.pending?.pick||'';setChip(p);$('pick').textContent=s.finished?'Đã kết thúc':(s.pending?(p==='B'?'Cái · Banker':'Con · Player'):'Đang quan sát');$('reason').textContent=s.finished?(s.reason||'Phiên đã kết thúc'):(s.pending?.reason||'Đang chờ API mở kết quả mới.');$('road').innerHTML=beads(s.last_seq)||'<span class="muted">Chưa có dữ liệu</span>'}
 else{setChip('');$('pick').textContent=selected?'Đã chọn bàn':'Chưa sẵn sàng';$('reason').textContent=selected?selected.analysis.detail:'Nhấn Nhận bàn để hệ thống chọn bàn có dữ liệu phù hợp.';$('road').innerHTML=selected?beads(selected.recent):'<span class="muted">10 kết quả gần nhất sẽ hiện ở đây</span>'}
 $('history').innerHTML=(state.history||[]).slice().reverse().map(x=>{const status=x.status||x.event||'',cls=status==='ĐÚNG'?'ok':status==='SAI'?'bad':status==='HÒA'?'draw':'info';return `<div class="item"><time>${new Date(x.at*1000).toLocaleTimeString('vi-VN',{hour:'2-digit',minute:'2-digit',second:'2-digit'})}</time><span><b>Bàn ${esc(x.table)}</b>${x.hand?' · Tay '+esc(x.hand)+' · '+esc(x.pick||'')+' → '+esc(x.result||''):''}</span><span class="st ${cls}">${esc(status)}</span></div>`}).join('')||'<div class="muted">Chưa có lịch sử.</div>';
}
async function loadTables(silent=false){
 if(tablesBusy||document.hidden)return;tablesBusy=true;
 try{const j=await call('tables');tables=j.tables||[];if(selected){const fresh=tables.find(t=>t.id===selected.id);if(fresh)selected=fresh}renderTables();if(!state?.session||state.session.finished)setOnline('Đã đồng bộ')}
 catch(e){setOnline('Lỗi API',false);if(!silent&&lastError!==e.message){toast(e.message);lastError=e.message}}
 finally{tablesBusy=false}
}
async function loadState(silent=false){
 if(statusBusy||document.hidden)return;statusBusy=true;
 try{const j=await call('status');state=j.state;lastError='';renderState();setOnline(state.session&&!state.session.finished?'Đang tự chấm':'Đang kết nối');}
 catch(e){setOnline('Mất kết nối',false);if(!silent&&lastError!==e.message){toast(e.message);lastError=e.message}}
 finally{statusBusy=false}
}
$('receive').onclick=async()=>{
 $('receive').disabled=true;
 try{await loadTables();const usable=tables.filter(t=>t.analysis&&t.analysis.usable).sort((a,b)=>b.analysis.score-a.analysis.score);
 if(!usable.length)throw new Error('Chưa có bàn đủ mẫu và tín hiệu đồng thuận. Bộ lọc sẽ chờ thay vì tạo dự đoán giả.');
 selected=usable[0];renderTables();$('selected').textContent='Bàn '+selected.id;$('pick').textContent='Đã chọn bàn';$('reason').textContent=selected.analysis.detail+' · Chất lượng dữ liệu '+selected.analysis.score+'/100. Nhấn Sẵn sàng để bắt đầu theo dõi.';$('road').innerHTML=beads(selected.recent);$('ready').disabled=false;toast('Đã chọn bàn '+selected.id,false);
 }catch(e){toast(e.message)}finally{$('receive').disabled=!!(state?.session&&!state.session.finished)}
};
$('reload').onclick=()=>loadTables(false);
$('ready').onclick=async()=>{
 if(!selected)return;$('ready').disabled=true;
 try{const j=await call('start',{table_id:selected.id});state=j.state;renderState();await loadState();toast('Đã bắt đầu. Hệ thống tự cập nhật và chấm kết quả.',false)}
 catch(e){toast(e.message);$('ready').disabled=false}
};
$('stop').onclick=async()=>{
 if(!confirm('Bạn muốn dừng theo dõi bàn hiện tại?'))return;
 try{const j=await call('stop');state=j.state;renderState();toast('Đã dừng phiên.',false)}catch(e){toast(e.message)}
};
// Tự khôi phục phiên đang chạy sau khi tải lại trang; polling không chồng request.
async function boot(){await Promise.all([loadTables(true),loadState(true)]);if(state?.session&&!state.session.finished)toast('Đã khôi phục phiên đang chạy.',false)}
boot();
setInterval(()=>loadState(true),2500);
setInterval(()=>loadTables(true),12000);
document.addEventListener('visibilitychange',()=>{if(!document.hidden){loadTables(true);loadState(true)}});
})();
</script></body></html>
