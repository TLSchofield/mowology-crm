<?php
// php tools/helper-reach.php [json]  — which CRM pages each helper toggle opens, read from the code (requirePermission /
// requireAnyPermission calls in public/crm). The walker uses it to know what a toggle must open and what it must NOT.
require_once dirname(__DIR__) . '/app/Modules/Team/Services/HelperGrants.php';
$root = dirname(__DIR__) . '/public/crm';
$pages = [];   // permission => [page]
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php') continue;
    $src = (string)file_get_contents($f->getPathname());
    $rel = substr($f->getPathname(), strlen($root));
    if (preg_match_all("/require(?:Any)?Permission\(\s*(\[[^\]]*\]|'[^']*')\s*\)/", $src, $m)) {
        foreach ($m[1] as $arg) { preg_match_all("/'([a-z_]+\.[a-z_]+)'/", $arg, $k); foreach ($k[1] as $perm) $pages[$perm][$rel] = true; }
    }
}
$out = [];
foreach (HelperGrants::GROUPS as $g => $def) {
    $reach = [];
    foreach ($def[2] as $perm) foreach (array_keys($pages[$perm] ?? []) as $p) $reach[$p][] = $perm;
    ksort($reach); $out[$g] = $reach;
}
$never = [];
foreach (HelperGrants::NEVER as $perm) foreach (array_keys($pages[$perm] ?? []) as $p) $never[$p][] = $perm;
ksort($never);
if (($argv[1] ?? '') === 'json') { echo json_encode(['groups' => $out, 'never' => $never], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n"; exit; }
foreach ($out as $g => $reach) { echo "## $g (" . HelperGrants::GROUPS[$g][0] . ")\n"; foreach ($reach as $p => $perms) echo "  $p  [" . implode(',', $perms) . "]\n"; if (!$reach) echo "  (no CRM page checks these keys directly: API/app only)\n"; }
echo "## NEVER (owner only)\n"; foreach ($never as $p => $perms) echo "  $p  [" . implode(',', $perms) . "]\n";
