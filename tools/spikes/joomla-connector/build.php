<?php
// php build.php <php_minimum> <out.zip>   builds the spike package with the given php_minimum
[$self, $min, $out] = $argv; $d = __DIR__;
function zipdir(string $dir, string $to, string $min): void {
    $z = new ZipArchive(); $z->open($to, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) { $rel = substr($f->getPathname(), strlen($dir) + 1); $z->addFromString(str_replace(chr(92), '/', $rel), str_replace('__PHPMIN__', $min, file_get_contents($f->getPathname()))); }
    $z->close();
}
$tmp = sys_get_temp_dir() . '/spkpkg'; @mkdir($tmp . '/packages', 0777, true);
zipdir("$d/plg", "$tmp/packages/plg_system_threadsafespike.zip", $min);
zipdir("$d/com", "$tmp/packages/com_threadsafespike.zip", $min);
$z = new ZipArchive(); $z->open($out, ZipArchive::CREATE | ZipArchive::OVERWRITE);
foreach (['pkg_threadsafespike.xml', 'script.php'] as $f) { $z->addFromString($f, str_replace('__PHPMIN__', $min, file_get_contents("$d/pkg/$f"))); }
foreach (glob("$tmp/packages/*.zip") as $f) { $z->addFile($f, 'packages/' . basename($f)); }
$z->close(); echo "built $out (php_minimum $min)\n";
