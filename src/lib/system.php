<?php
declare(strict_types=1);
namespace Headroom;
require_once __DIR__.'/templates.php';
// Linux's page-aligned unlimited sentinel. Docker's --memory 0 means 'leave unchanged'.
const UNLIMITED_MEMORY = 9223372036854771712;

function meminfo(): array {
    preg_match_all('/^(\w+):\s+(\d+) kB/m',text('/proc/meminfo'),$m,PREG_SET_ORDER);
    $out=[]; foreach ($m as $row) $out[$row[1]]=(int)$row[2]*1024;
    if (!isset($out['MemTotal'],$out['MemAvailable'])) throw new \RuntimeException('Memory information is unavailable.');
    return $out;
}
function psi(): array {
    $out=['some'=>null,'full'=>null];
    foreach (explode("\n",text('/proc/pressure/memory')) as $row) if (preg_match('/^(some|full) avg10=([0-9.]+)/',$row,$m)) $out[$m[1]]=(float)$m[2];
    return $out;
}
function arc(): array {
    $out=[];
    foreach (explode("\n",text('/proc/spl/kstat/zfs/arcstats')) as $line) {
        $p=preg_split('/\s+/',trim($line));
        if (count($p)===3 && ctype_digit($p[2])) $out[$p[0]]=(int)$p[2];
    }
    $hits=$out['hits']??0; $miss=$out['misses']??0;
    return ['size'=>$out['size']??0,'target'=>$out['c']??0,'max'=>(int)text('/sys/module/zfs/parameters/zfs_arc_max'),
        'hit_percent'=>$hits+$miss ? round(100*$hits/($hits+$miss),2) : null, 'present'=>is_file('/proc/spl/kstat/zfs/arcstats')];
}
function cgroup(int $pid, bool $vm=false): string {
    if (!preg_match('/^0::(\/[^\n]*)$/m',text('/proc/'.$pid.'/cgroup'),$m)) return '';
    $p=$m[1]; if ($vm) $p=preg_replace('#/emulator$#','',$p);
    if ($p==='/' || str_contains($p,'..')) return '';
    $real=realpath('/sys/fs/cgroup'.$p);
    return $real && str_starts_with($real,'/sys/fs/cgroup/') ? $real : '';
}
function cgroup_pids(string $cg): array {
    if ($cg==='' || !is_dir($cg)) return [];
    $paths=[$cg.'/cgroup.procs'];
    $it=new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($cg,\FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) if ($f->getFilename()==='cgroup.procs') $paths[]=$f->getPathname();
    $pids=[];
    foreach ($paths as $path) foreach (explode("\n",text($path)) as $p) if (ctype_digit($p) && (int)$p>1) $pids[(int)$p]=true;
    return array_keys($pids);
}
function policy(array $c, string $id): array {
    return $c['items'][$id] ?? ['level'=>$c['default_level'],'whole'=>false,'reserve_mib'=>0,'eligible'=>false];
}
function container_root(string $path, string $id): string {
    if (!preg_match('/^[a-f0-9]{64}$/D',$id)) return '';
    return preg_match('#^(/sys/fs/cgroup/(?:[^/]+/)*(?:docker-)?'.$id.'(?:\.scope)?)(?:/|$)#',$path,$m)?$m[1]:'';
}
function container_group(string $id, int $pid): string {
    $fromPid=container_root(cgroup($pid),$id);
    foreach (array_filter([$fromPid,'/sys/fs/cgroup/docker/'.$id,'/sys/fs/cgroup/system.slice/docker-'.$id.'.scope']) as $path) if (is_file($path.'/memory.current')) return $path;
    return '';
}
function restore_legacy_memberships(array $items): int {
    $owners=[]; $hostns=@readlink('/proc/1/ns/pid'); $moved=0;
    foreach ($items as $item) if ($item['kind']==='docker' && $item['state']==='running' && $item['cgroup']) {
        $ns=@readlink('/proc/'.$item['pid'].'/ns/pid');
        if ($ns && $ns!==$hostns) $owners[$ns][]=$item;
    }
    foreach (glob('/sys/fs/cgroup/zram-protected/*/cgroup.procs')?:[] as $path) {
        foreach (explode("\n",text($path)) as $pid) {
            if (!ctype_digit($pid)) continue;
            $ns=@readlink('/proc/'.$pid.'/ns/pid'); $matches=$owners[$ns?:'']??[];
            if (count($matches)!==1 || !str_starts_with(cgroup((int)$pid),'/sys/fs/cgroup/zram-protected/')) continue;
            if (@readlink('/proc/'.$pid.'/ns/pid')!==$ns) continue;
            try { write_kernel($matches[0]['cgroup'].'/cgroup.procs',$pid); $moved++; }
            catch (\Throwable $e) { if(is_dir('/proc/'.$pid)) throw $e; }
        }
    }
    return $moved;
}
/** Does the kernel's memory.swap.max text satisfy the wanted cap? null = unlimited ("max"); numbers are rounded down to whole pages by the kernel. */
function swap_limit_matches(?int $wanted, string $live): bool {
    if ($wanted===null) return $live==='max';
    if (!ctype_digit($live)) return false;
    $diff=$wanted-(int)$live;
    return $diff>=0 && $diff<65536;
}
/** Live compressed-swap state of one container's own cgroup. 'ok' is true when nothing is wanted or the kernel reports the wanted cap. */
function swap_state(string $cg, ?int $wanted): array {
    $file=$cg===''?'':$cg.'/memory.swap.max'; $supported=$file!=='' && is_file($file);
    $live=$supported?text($file):null;
    return ['supported'=>$cg===''?null:$supported,'wanted'=>$wanted,'live'=>$live,'current'=>$supported?(int)text($cg.'/memory.swap.current'):0,
        'ok'=>$wanted===null || ($live!==null && swap_limit_matches($wanted,$live)),'error'=>null];
}
/**
 * Write memory.swap.max in a container's OWN cgroup (null = max) and read it back. Returns true when it changed the value.
 * Never touches a parent group; a kernel that lacks the file or refuses the write is reported, not worked around.
 */
function write_swap_limit(string $cg, ?int $bytes): bool {
    if (!str_starts_with($cg,'/sys/fs/cgroup/') || str_contains($cg,'..')) throw new \RuntimeException('The container control group could not be verified.');
    $file=$cg.'/memory.swap.max';
    if (!is_file($file)) throw new \RuntimeException('This kernel does not offer a per-container swap limit: the container control group has no memory.swap.max.');
    if (swap_limit_matches($bytes,text($file))) return false;
    if (@file_put_contents($file,$bytes===null?'max':(string)$bytes)===false) throw new \RuntimeException('The kernel refused the swap limit ('.(error_get_last()['message']??'write failed').').');
    $live=text($file);
    if (!swap_limit_matches($bytes,$live)) throw new \RuntimeException('The kernel accepted the swap limit but the container still reports '.$live.'.');
    return true;
}
/** Same kernel page rounding as the swap cap; null = unlimited ("max"). */
function soft_limit_matches(?int $wanted, string $live): bool { return swap_limit_matches($wanted,$live); }
/** Live soft-limit (memory.high) state of one container's own cgroup. 'ok' is true when nothing is wanted or the kernel reports the wanted value. */
function soft_state(string $cg, ?int $wanted): array {
    $file=$cg===''?'':$cg.'/memory.high'; $supported=$file!=='' && is_file($file);
    $live=$supported?text($file):null;
    return ['supported'=>$cg===''?null:$supported,'wanted'=>$wanted,'live'=>$live,
        'ok'=>$wanted===null || ($live!==null && soft_limit_matches($wanted,$live)),'error'=>null];
}
/**
 * Write memory.high in a container's OWN cgroup (null = max) and read it back. Returns true when it changed the value.
 * Docker cannot set memory.high; above it the kernel throttles the app and reclaims its memory instead of killing it.
 * $root is only a test seam for a temporary directory standing in for /sys/fs/cgroup/.
 */
function write_soft_limit(string $cg, ?int $bytes, string $root='/sys/fs/cgroup/'): bool {
    if (!str_starts_with($cg,$root) || str_contains($cg,'..')) throw new \RuntimeException('The container control group could not be verified.');
    $file=$cg.'/memory.high';
    if (!is_file($file)) throw new \RuntimeException('This kernel does not offer a per-container soft limit: the container control group has no memory.high.');
    if (soft_limit_matches($bytes,text($file))) return false;
    if (@file_put_contents($file,$bytes===null?'max':(string)$bytes)===false) throw new \RuntimeException('The kernel refused the soft limit ('.(error_get_last()['message']??'write failed').').');
    $live=text($file);
    if (!soft_limit_matches($bytes,$live)) throw new \RuntimeException('The kernel accepted the soft limit but the container still reports '.$live.'.');
    return true;
}
/** Re-read the soft state of every container that has a saved soft limit (after the daemon wrote it) and attach any refusal. */
function soft_results(array $c, array $items, array $errors): array {
    foreach ($items as $id=>$item) if ($item['kind']==='docker' && isset($c['soft_limits'][$item['name']])) {
        $state=soft_state($item['cgroup'],$c['soft_limits'][$item['name']]);
        if (isset($errors[$item['name']])) { $state['error']=$errors[$item['name']]; $state['ok']=false; }
        $items[$id]['soft']=$state;
    }
    return $items;
}
/**
 * Refuse a soft limit that is unsafe, naming why. $hard is the container's memory limit (0 = none), $usage its current use when running
 * (null when stopped). memory.high below use makes the kernel throttle the app hard at once, so room above use is required.
 */
function soft_limit_check(int $bytes, int $hard, ?int $usage, int $ram): void {
    if ($bytes < SOFT_LIMIT_MIN) throw new \InvalidArgumentException('A soft limit must be at least 64 MiB.');
    if ($bytes > $ram) throw new \InvalidArgumentException('A soft limit cannot be above the server\'s RAM.');
    if ($hard > 0 && $bytes >= $hard) throw new \InvalidArgumentException('The soft limit must be below the app\'s memory limit of '.round($hard/GIB,2).' GiB.');
    if ($usage !== null && $bytes < $usage+max(256*MIB,(int)($usage*.1))) throw new \RuntimeException('That soft limit is too close to current use ('.round($usage/GIB,2).' GiB): the app would be throttled at once. Leave at least 10% or 256 MiB of room, whichever is larger.');
}
/** The limit as saved in the template: a --memory flag wins over Unraid's Memory field (it comes later on the docker command line). */
function template_limit_text(array $fields): ?string {
    foreach (parameter_entries($fields['params']) as $entry) if (in_array($entry['flag'],['--memory','-m'],true) && is_string($entry['value'])) $flag=$entry['value'];
    return $flag??($fields['memory']!==''?$fields['memory']:null);
}
/** Re-read the swap state of every container that has a saved limit (after the daemon wrote it) and attach any refusal. */
function swap_results(array $c, array $items, array $errors): array {
    foreach ($items as $id=>$item) if ($item['kind']==='docker' && isset($c['swap_limits'][$item['name']])) {
        $state=swap_state($item['cgroup'],$c['swap_limits'][$item['name']]);
        if (isset($errors[$item['name']])) { $state['error']=$errors[$item['name']]; $state['ok']=false; }
        $items[$id]['swap']=$state;
    }
    return $items;
}
function docker_items(array $c): array {
    if (!file_exists('/var/run/docker.sock')) return [];
    $ids=preg_split('/\s+/',run(['docker','ps','-aq','--no-trunc']));
    if (!$ids || $ids===['']) return [];
    $format='{"id":{{json .Id}},"name":{{json .Name}},"pid":{{.State.Pid}},"running":{{.State.Running}},"limit":{{.HostConfig.Memory}},"cpu_shares":{{.HostConfig.CpuShares}},"cpuset":{{json .HostConfig.CpusetCpus}},"native_score":{{.HostConfig.OomScoreAdj}},"restart":{{json .HostConfig.RestartPolicy.Name}}}';
    $rows=explode("\n",run(array_merge(['docker','inspect','--format',$format],$ids)));
    $out=[]; $templates=template_index();
    foreach ($rows as $row) {
        $d=json_decode($row,true,32,JSON_THROW_ON_ERROR); $name=ltrim($d['name'],'/');
        $id='docker:'.$name; $cg=$d['running'] ? container_group($d['id'],(int)$d['pid']) : '';
        $paths=$templates[$name]??[]; $hasTemplate=count($paths)===1;
        $fields=$hasTemplate?template_fields((string)file_get_contents($paths[0])):null;
        $flag=$hasTemplate?priority_score($fields['params']):null;
        $cpuFlag=null; $cpuError=null;
        if($hasTemplate) { try { $cpuFlag=cpu_shares_flag($fields['params']); } catch(\InvalidArgumentException $e) { $cpuError=$e->getMessage(); } }
        $desired=$hasTemplate?($flag??0):(int)$d['native_score'];
        $out[$id]=['id'=>$id,'name'=>$name,'kind'=>'docker','state'=>$d['running']?'running':'stopped',
            'container_id'=>$d['id'],'pid'=>(int)$d['pid'],'cgroup'=>$cg,'usage'=>$cg?(int)text($cg.'/memory.current'):0,
            'limit'=>(int)$d['limit']>=UNLIMITED_MEMORY?0:(int)$d['limit'],'limit_template'=>$hasTemplate?template_limit_text($fields):null,'restart'=>$d['restart'],
            'swap'=>swap_state($cg,$c['swap_limits'][$name]??null),'soft'=>soft_state($cg,$c['soft_limits'][$name]??null),
            'cpu_shares'=>(int)$d['cpu_shares'],'cpu_weight'=>$cg&&is_file($cg.'/cpu.weight')?(int)text($cg.'/cpu.weight'):null,
            'cpu_template'=>$cpuFlag,'cpu_template_error'=>$cpuError,
            'cpuset'=>$d['cpuset']===''?null:$d['cpuset'],'cpuset_template'=>$hasTemplate?($fields['cpuset']===''?null:$fields['cpuset']):null,
            'adj'=>$d['pid']?(int)text('/proc/'.$d['pid'].'/oom_score_adj'):null,
            'whole_actual'=>$cg?(int)text($cg.'/memory.oom.group'):null,
            'reserve_min'=>$cg?(int)text($cg.'/memory.min'):0,'reserve_low'=>$cg?(int)text($cg.'/memory.low'):0,
            'native_score'=>(int)$d['native_score'],'template_available'=>$hasTemplate,'template_priority'=>$flag,
            'policy'=>docker_policy($c,$id,$desired,$hasTemplate?'template':'docker'),'pids'=>$cg?cgroup_pids($cg):[]];
    }
    return $out;
}
function host_items(array $c): array {
    $names=CORE;
    foreach (array_keys($c['items']) as $id) if (str_starts_with($id,'proc:')) $names[]=substr($id,5);
    $names=array_unique($names); $map=[]; $hostns=@readlink('/proc/1/ns/pid');
    foreach (explode("\n",run(['ps','-e','-o','pid=,comm='])) as $line) {
        if (!preg_match('/^\s*(\d+)\s+(.+)$/',$line,$m)) continue;
        $pid=(int)$m[1]; $name=trim($m[2]);
        if (!in_array($name,$names,true) || @readlink('/proc/'.$pid.'/ns/pid')!==$hostns) continue;
        $cg=text('/proc/'.$pid.'/cgroup');
        if (preg_match('#(?:/docker/|docker-[a-f0-9]+\.scope)#',$cg)) continue;
        $map[$name][]=$pid;
    }
    $out=[];
    foreach ($names as $name) {
        $id='proc:'.$name; $pids=$map[$name]??[]; $usage=0;
        foreach ($pids as $pid) if (preg_match('/^VmRSS:\s+(\d+)/m',text('/proc/'.$pid.'/status'),$m)) $usage+=(int)$m[1]*1024;
        $out[$id]=['id'=>$id,'name'=>$name,'kind'=>'proc','state'=>$pids?'running':'idle','usage'=>$usage,'limit'=>0,
            'adj'=>$pids?(int)text('/proc/'.$pids[0].'/oom_score_adj'):null,'pids'=>$pids,'cgroup'=>'',
            'core'=>in_array($name,CORE,true),'policy'=>policy($c,$id)];
    }
    return $out;
}
function vm_items(array $c): array {
    if (!file_exists('/var/run/libvirt/libvirt-sock')) return [];
    $out=[];
    foreach (explode("\n",run(['virsh','list','--all','--name'])) as $name) {
        if ($name==='' || !valid_id('vm:'.$name)) continue;
        $id='vm:'.$name; $pid=(int)text('/run/libvirt/qemu/'.$name.'.pid');
        $cg=$pid?cgroup($pid,true):'';
        $out[$id]=['id'=>$id,'name'=>$name,'kind'=>'vm','state'=>$cg?'running':'stopped','pid'=>$pid,'cgroup'=>$cg,
            'usage'=>$cg?(int)text($cg.'/memory.current'):0,'limit'=>0,'adj'=>$pid?(int)text('/proc/'.$pid.'/oom_score_adj'):null,
            'pids'=>$cg?cgroup_pids($cg):[],'policy'=>policy($c,$id),
            'reserve_min'=>$cg?(int)text($cg.'/memory.min'):0,'reserve_low'=>$cg?(int)text($cg.'/memory.low'):0];
    }
    return $out;
}
function inventory(array $c): array { return docker_items($c)+vm_items($c)+host_items($c); }
function reservation_check(array $c, array $items): void {
    $sum=0;
    foreach ($c['items'] as $id=>$p) {
        $bytes=$p['reserve_mib']*MIB; $sum+=$bytes;
        $limit=$items[$id]['limit']??0;
        if ($limit && $bytes>$limit) throw new \InvalidArgumentException('Reservation exceeds the memory limit for '.$id);
    }
    if ($sum > meminfo()['MemTotal']/4) throw new \InvalidArgumentException('Total reservations may not exceed 25% of physical RAM.');
}
function reservation_parents(array $c, array $items): void {
    $wanted=[]; $baseline=json_file(RUN.'/reservation-parents.json');
    foreach ($items as $id=>$item) {
        $p=$item['kind']==='docker'?$item['policy']:policy($c,$id); if (!$item['cgroup'] || !$p['reserve_mib']) continue;
        $field=$p['level']==='never'?'memory.min':'memory.low';
        for ($parent=dirname($item['cgroup']); str_starts_with($parent,'/sys/fs/cgroup/'); $parent=dirname($parent)) {
            $path=$parent.'/'.$field; $wanted[$path]=($wanted[$path]??0)+$p['reserve_mib']*MIB;
            if (!isset($baseline[$path])) $baseline[$path]=(int)text($path);
        }
    }
    save_json(RUN.'/reservation-parents.json',$baseline);
    foreach ($baseline as $path=>$original) if (is_file($path)) write_kernel($path,max($original,$wanted[$path]??0));
}
function apply_policy(array $c, ?array $items=null): array {
    $items ??= inventory($c); reservation_check($c,$items); $errors=[]; $changed=0; $repairs=[]; $swapApplied=[]; $swapErrors=[]; $softApplied=[]; $softErrors=[];
    try { reservation_parents($c,$items); } catch (\Throwable $e) { $errors[]=$e->getMessage(); }
    foreach ($items as $id=>$item) {
        if ($item['kind']==='docker' && $item['state']==='running' && !$item['cgroup']) { $errors[]=$id.': container control group could not be verified.'; continue; }
        $p=$item['kind']==='docker'?$item['policy']:policy($c,$id); $score=$p['score']??LEVELS[$p['level']];
        foreach ($item['pids'] as $pid) {
            // Recheck identity's cgroup before writing a PID that may have exited.
            if (!is_file('/proc/'.$pid.'/oom_score_adj')) continue;
            if ($item['cgroup'] && !str_starts_with(cgroup($pid).'/',$item['cgroup'].'/')) continue;
            if ($item['kind']==='proc' && (text('/proc/'.$pid.'/comm')!==$item['name'] || @readlink('/proc/'.$pid.'/ns/pid')!==@readlink('/proc/1/ns/pid'))) continue;
            if((int)text('/proc/'.$pid.'/oom_score_adj')===$score) continue;
            try { write_kernel('/proc/'.$pid.'/oom_score_adj',$score); $changed++; if($item['kind']==='docker') $repairs[$item['name']]=($repairs[$item['name']]??0)+1; }
            catch (\Throwable $e) { if (is_dir('/proc/'.$pid)) $errors[]=$id.': '.$e->getMessage(); }
        }
        $cg=$item['cgroup'];
        if (!$cg) continue;
        try {
            if ($item['kind']==='docker') write_kernel($cg.'/memory.oom.group',$p['whole']?1:0);
            write_kernel($cg.'/memory.min',$p['level']==='never'?$p['reserve_mib']*MIB:0);
            write_kernel($cg.'/memory.low',$p['level']==='last'?$p['reserve_mib']*MIB:0);
        } catch (\Throwable $e) { if (is_dir($cg)) $errors[]=$id.': '.$e->getMessage(); }
        // Compressed-swap allowance: the container's own cgroup only, never a parent. Refusals are reported apart from protection errors.
        $wanted=$item['kind']==='docker'?($c['swap_limits'][$item['name']]??null):null;
        if ($wanted!==null) {
            try { if (write_swap_limit($cg,$wanted)) $swapApplied[]=$item['name']; }
            catch (\Throwable $e) { if (is_dir($cg)) $swapErrors[$item['name']]=$e->getMessage(); }
        }
        // Soft limit (memory.high): same rules, own cgroup only.
        $soft=$item['kind']==='docker'?($c['soft_limits'][$item['name']]??null):null;
        if ($soft!==null) {
            try { if (write_soft_limit($cg,$soft)) $softApplied[]=$item['name']; }
            catch (\Throwable $e) { if (is_dir($cg)) $softErrors[$item['name']]=$e->getMessage(); }
        }
    }
    return ['processes'=>$changed,'repairs'=>$repairs,'errors'=>$errors,'swap_applied'=>$swapApplied,'swap_errors'=>$swapErrors,'soft_applied'=>$softApplied,'soft_errors'=>$softErrors];
}
function update_memory(string $id, int $bytes): void {
    $args=['docker','update','--memory',(string)($bytes?:UNLIMITED_MEMORY)];
    if (!$bytes) $args=array_merge($args,['--memory-swap','-1']);
    $args[]=$id; run($args);
    $pid=(int)run(['docker','inspect','--format','{{.State.Pid}}',$id]);
    if ($pid>0) {
        $cg=container_group($id,$pid); $actual=text($cg.'/memory.max');
        if (!$cg || (!$bytes && $actual!=='max') || ($bytes && ($actual==='max' || abs((int)$actual-$bytes)>=4096))) throw new \RuntimeException('Docker did not apply the requested memory limit. Check the live setting before retrying.');
    }
}
/** A new hard memory limit (0 = none) must stay strictly above the app's soft limit. */
function hard_limit_check(int $bytes, ?int $soft): void {
    if ($bytes && $soft!==null && $bytes<=$soft) throw new \InvalidArgumentException('This app has a soft limit of '.round($soft/GIB,2).' GiB. Lower the soft limit first: the memory limit must stay above it.');
}
function set_limit(string $name, int $bytes): void {
    $items=docker_items(config()); $item=$items['docker:'.$name]??null;
    if (!$item) throw new \RuntimeException('Container not found.');
    integer($bytes,0,meminfo()['MemTotal'],'Memory limit');
    if ($bytes && $bytes < 64*MIB) throw new \InvalidArgumentException('Limit must be at least 64 MiB.');
    if ($bytes && $item['state']==='running' && $bytes < $item['usage']+max(256*MIB,(int)($item['usage']*.1))) throw new \RuntimeException('That limit is too close to current use. Leave at least 10% or 256 MiB of room, whichever is larger.');
    hard_limit_check($bytes,config()['soft_limits'][$name]??null);
    if ($bytes && $item['policy']['reserve_mib']*MIB>$bytes) throw new \InvalidArgumentException('Lower the reservation before lowering the app limit.');
    $path=template_for($name); $old=(string)file_get_contents($path);
    $xml=simplexml_load_string($old,'SimpleXMLElement',LIBXML_NONET);
    $new=template_with_limit($old,$bytes,native_memory_supported());
    if ($new===$old && $item['limit']===$bytes) return;
    if (!simplexml_load_string($new,'SimpleXMLElement',LIBXML_NONET)) throw new \RuntimeException('Template validation failed.');
    $backup=backup($path);
    $restore=json_file(CONFIG.'/restore.json');
    if (!isset($restore['limits'][$name])) { $restore['limits'][$name]=['limit'=>$item['limit'],'params'=>(string)$xml->ExtraParams,'memory'=>trim((string)$xml->Memory)]; save_json(CONFIG.'/restore.json',$restore); }
    update_memory($item['container_id'],$bytes);
    try { atomic($path,$new,0644); }
    catch (\Throwable $e) {
        try { update_memory($item['container_id'],$item['limit']); }
        catch (\Throwable $rollback) { throw new \RuntimeException('Template save and live rollback failed. Backup: '.$backup.'; '.$rollback->getMessage()); }
        throw $e;
    }
}
/** docker update --cpu-shares applies live with no restart; the result is read back from Docker's own record. */
function update_cpu_shares(string $id, int $shares): void {
    integer($shares,CPU_SHARES_MIN,CPU_SHARES_MAX,'CPU shares');
    run(['docker','update','--cpu-shares',(string)$shares,$id]);
    if ((int)run(['docker','inspect','--format','{{.HostConfig.CpuShares}}',$id])!==$shares) throw new \RuntimeException('Docker did not apply the requested CPU priority. Check the live setting before retrying.');
}
/** Named CPU priority: Docker's --cpu-shares saved in the Unraid template (Normal removes the flag), then applied live. */
function set_cpu_priority(string $name, string $level): void {
    if (!isset(CPU_LEVELS[$level])) throw new \InvalidArgumentException('Choose one of: '.implode(', ',array_keys(CPU_LEVELS)).'.');
    $item=docker_items(config())['docker:'.$name]??null;
    if (!$item) throw new \RuntimeException('Container not found.');
    if (!$item['template_available']) throw new \RuntimeException('Save a unique Unraid template for '.$name.' first, so the CPU priority survives updates.');
    $shares=CPU_LEVELS[$level];
    $template=set_template_cpu_shares($name,$level==='normal'?null:$shares);
    try { if (cpu_effective($item['cpu_shares'])!==$shares) update_cpu_shares($item['container_id'],$shares); }
    catch (\Throwable $e) { if ($template['changed']) atomic($template['path'],$template['old'],0644); throw $e; }
}
/**
 * Per-container compressed-swap allowance: null = unlimited, 0 = none, else bytes. Saved in Headroom's own settings and written to the
 * container's own cgroup (the daemon re-applies it after every restart). A kernel refusal leaves the saved setting unchanged.
 */
function set_swap_limit(string $name, ?int $bytes): array {
    $c=config(); $item=docker_items($c)['docker:'.$name]??null;
    if (!$item) throw new \RuntimeException('Container not found.');
    $new=$c;
    if ($bytes===null) unset($new['swap_limits'][$name]); else $new['swap_limits'][$name]=$bytes;
    $new=validate($new); $live=false; $cg=$item['cgroup'];
    if ($item['state']==='running') {
        if (!$cg) throw new \RuntimeException('The container control group could not be verified; nothing was changed.');
        $previous=$item['swap']['live'];
        if ($bytes!==null || $item['swap']['supported']) write_swap_limit($cg,$bytes);
        $live=true;
        try { save_config($new); }
        catch (\Throwable $e) { if ($previous!==null) @file_put_contents($cg.'/memory.swap.max',$previous); throw $e; }
    } else save_config($new);
    $current=$cg?(int)text($cg.'/memory.swap.current'):0;
    return ['live'=>$live,'current'=>$current,'over'=>$live && $bytes!==null && $current>$bytes];
}
/**
 * Per-container soft memory limit (memory.high): null removes it (max), else bytes. Saved in Headroom's own settings and written to the
 * container's own cgroup (the daemon re-applies it after every restart). Any refusal changes nothing.
 */
function set_soft_limit(string $name, ?int $bytes): array {
    $c=config(); $item=docker_items($c)['docker:'.$name]??null;
    if (!$item) throw new \RuntimeException('Container not found.');
    $running=$item['state']==='running';
    if ($bytes!==null) soft_limit_check($bytes,$item['limit'],$running?$item['usage']:null,meminfo()['MemTotal']);
    $new=$c;
    if ($bytes===null) unset($new['soft_limits'][$name]); else $new['soft_limits'][$name]=$bytes;
    $new=validate($new); $live=false; $cg=$item['cgroup'];
    if ($running) {
        if (!$cg) throw new \RuntimeException('The container control group could not be verified; nothing was changed.');
        apply_soft_limit($cg,$bytes,$item['soft']['live'],$item['soft']['supported'],fn()=>save_config($new));
        $live=true;
    } else save_config($new);
    return ['live'=>$live];
}
/** Write memory.high, then run $save; if $save fails the previous live value is put back. $supported false + removal needs no write. */
function apply_soft_limit(string $cg, ?int $bytes, ?string $previous, ?bool $supported, callable $save, string $root='/sys/fs/cgroup/'): void {
    if ($bytes!==null || $supported) write_soft_limit($cg,$bytes,$root);
    try { $save(); }
    catch (\Throwable $e) { if ($previous!==null) @file_put_contents($cg.'/memory.high',$previous); throw $e; }
}
function arc_config(string $old, int $bytes): string {
    $lines=explode("\n",rtrim($old)); $found=false;
    foreach ($lines as &$line) {
        if (!preg_match('/^\s*options\s+zfs(?:\s|$)/',$line)) continue;
        $parts=explode('#',$line,2); $line=rtrim(preg_replace('/\s+zfs_arc_max=\S+/','',$parts[0]));
        if (!$found) { $line.=' zfs_arc_max='.$bytes; $found=true; }
        if(isset($parts[1])) $line.=' #'.$parts[1];
    }
    unset($line);
    if (!$found) $lines[]='options zfs zfs_arc_max='.$bytes;
    return implode("\n",$lines)."\n";
}
function set_arc(int $bytes): void {
    $mem=meminfo();
    if (!is_file('/sys/module/zfs/parameters/zfs_arc_max')) throw new \RuntimeException('ZFS is not loaded.');
    if ($bytes<GIB || $bytes>$mem['MemTotal']/2) throw new \InvalidArgumentException('ARC maximum must be between 1 GiB and half of physical RAM.');
    if ($bytes < (int)text('/sys/module/zfs/parameters/zfs_arc_min')) throw new \InvalidArgumentException('Maximum cannot be below the current ARC minimum.');
    $oldRuntime=text('/sys/module/zfs/parameters/zfs_arc_max');
    $paths=['/boot/config/modprobe.d/zfs.conf','/etc/modprobe.d/zfs.conf']; $old=[];
    foreach ($paths as $path) { $old[$path]=is_file($path)?(string)file_get_contents($path):null; backup($path); }
    try {
        foreach ($paths as $path) atomic($path,arc_config($old[$path]??'',$bytes),0644);
        write_kernel('/sys/module/zfs/parameters/zfs_arc_max',$bytes);
    } catch (\Throwable $e) {
        foreach ($paths as $path) { if ($old[$path]!==null) atomic($path,$old[$path],0644); elseif (is_file($path)) unlink($path); }
        write_kernel('/sys/module/zfs/parameters/zfs_arc_max',$oldRuntime); throw $e;
    }
}
function public_items(array $items): array {
    foreach ($items as &$item) unset($item['pids'],$item['cgroup'],$item['container_id'],$item['pid']);
    unset($item); return $items;
}
function explain(array $c, array $sample, array $items): string {
    $early=[]; $last=[]; $never=[];
    foreach ($items as $id=>$item) {
        $p=$item['policy'];
        if (str_starts_with($id,'proc:')) continue;
        if (($p['score']??LEVELS[$p['level']])>0) $early[]=substr($id,strpos($id,':')+1);
        if ($p['level']==='last') $last[]=substr($id,strpos($id,':')+1);
        if ($p['level']==='never') $never[]=substr($id,strpos($id,':')+1);
    }
    $text='About '.round(($sample['available']??0)/GIB,1).' GiB is available now. ';
    $text.=($early?implode(', ',$early).' may be stopped before normal-priority apps. ':'Containers follow their native Docker priority; no flag means Normal. ');
    if ($last) $text.=implode(', ',$last).' are preferred to keep running. ';
    $text.='Core Unraid services'.($never?' and '.implode(', ',$never):'').' are excluded from memory kills. These are preferences, not a guaranteed order. App limits still apply. ';
    return $text.($c['act_early']?'Early action is enabled only for apps you explicitly allowed.':'Headroom will not proactively stop apps; early action is off.');
}
