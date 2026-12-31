<?php
// hsk_deadlink.php — site-wide internal link checker (dir-form aware).
// Usage: php hsk_deadlink.php [releaseRoot] [siteHost]
//   releaseRoot default ../release
//   siteHost      default www.hsklist.com   (bare host auto-included; anything else = external, skipped)
// Fixes the old blind spots: (1) only globbed *.html + lists/*.html -> MISSED all dir-form <name>/index.html pages;
// (2) only matched www-prefixed absolute URLs -> bare-domain & other self absolute links skipped;
// (3) no reconciliation output. Now recurses all .html, normalises ANY own-origin absolute prefix to a local path,
// and scans relative links too. Prints pages/refs/selfabs/dead for before-after accounting.
$root   = rtrim($argv[1] ?? '../release', '/\\');
$host   = strtolower($argv[2] ?? 'www.hsklist.com');
$hosts  = array_unique([$host, preg_replace('/^www\./','',$host)]); // treat www + bare as same origin
$pages  = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $fi){ if(preg_match('~\.html$~i',$fi->getPathname())) $pages[]=str_replace('\\','/',$fi->getPathname()); }
$tot=0;$absNorm=0;$dead=0;$deadlist=array();
foreach($pages as $pf){
  $c=file_get_contents($pf); $dir=dirname($pf);
  if(preg_match_all('~(?:href|src)="([^"#]+?)(?:#[^"]*)?"~i',$c,$m)){
    foreach($m[1] as $u){
      if($u==='') continue;
      if(preg_match('~^(mailto:|tel:|data:|javascript:|about:)~i',$u)) continue;
      if(preg_match('~^https?://~i',$u)){
        $h=strtolower((string)parse_url($u,PHP_URL_HOST));
        if(!in_array($h,$hosts,true)) continue;           // true external -> not our concern
        $path=(string)parse_url($u,PHP_URL_PATH);
        if($path==='') $path='/';
        $u=$path; $absNorm++;
      } elseif(preg_match('~^//~',$u)){ continue; }        // protocol-relative external
      // resolve relative-to-root
      if($u[0]==='/'){ $joined=$root.$u; }
      else { $joined=$dir.'/'.$u; }
      $joined=str_replace('\\','/',$joined);
      $joined=preg_replace('~/{2,}~','/',$joined);
      $tot++;
      if($u==='/'||$u==='') continue;                       // root always ok
      $ok = file_exists($joined) || file_exists($joined.'.html') || (is_dir($joined)&&file_exists($joined.'/index.html'));
      if(!$ok){ $dead++; $deadlist[]=str_replace($root.'/','',$pf).' -> '.$u; }
    }
  }
}
echo "PAGES=".count($pages)." REFS=$tot SELFABS=$absNorm DEAD=$dead\n";
foreach(array_slice($deadlist,0,40) as $b) echo "DEAD: $b\n";
