<?php
/** 0.9.4 stale opcache after a command-line update. Temporary files only; no WordPress. */
namespace {
$options = [];
function get_option($k, $d = false) { global $options; return $options[$k] ?? $d; }
function update_option($k, $v, $autoload = null) { global $options; $options[$k] = $v; return true; }
require __DIR__ . '/../includes/CodeCache.php';
use WD29\Bridge\CodeCache;
$checks = 0;
function ok($cond, $what) { global $checks; $checks++; if (!$cond) { fwrite(STDERR, "FAIL: $what\n"); exit(1); } }
$dir = sys_get_temp_dir() . '/wd29-code-cache-' . getmypid();
@mkdir($dir . '/includes', 0700, true);
$main = $dir . '/plugin.php';
$write = function ($v, $t) use ($main, $dir) { file_put_contents($main, "<?php\ndefine('WD29_BRIDGE_VERSION', '$v');\n"); file_put_contents($dir . '/includes/A.php', '<?php'); file_put_contents($dir . '/includes/readme.txt', 'x'); touch($main, $t); clearstatcache(); };
$dropped = [];
CodeCache::$invalidator = function ($files) use (&$dropped) { $dropped[] = $files; return count($files); };

$write('0.9.4', 1000);
ok(CodeCache::diskVersion($main) === '0.9.4', 'reads the version on disk');
ok(CodeCache::files($dir) === [$dir . '/includes/A.php', $main], 'lists PHP files only');
ok(CodeCache::check('0.9.4', $main) === 'updated' && count($dropped) === 1, 'first load records the version and drops once');
ok($options['wd29_bridge_code'] === ['v' => '0.9.4', 'm' => 1000], 'stored version and mtime');
ok(CodeCache::check('0.9.4', $main) === 'same' && count($dropped) === 1, 'nothing changed: one stat, no drop');

$write('0.9.5', 2000); // wp-cli installed 0.9.5; the web still runs cached 0.9.4
ok(CodeCache::check('0.9.4', $main) === 'stale' && count($dropped) === 2, 'old code drops the cache');
ok($options['wd29_bridge_code']['v'] === '0.9.4', 'old code does not record anything');
ok(CodeCache::check('0.9.4', $main) === 'stale', 'still stale until a request compiles the new files');
ok(CodeCache::check('0.9.5', $main) === 'updated' && count($dropped) === 4, 'new code drops leftovers once and records');
ok(CodeCache::check('0.9.5', $main) === 'same', 'then quiet');

$write('0.9.5', 3000); // same version re-copied
ok(CodeCache::check('0.9.5', $main) === 'touched' && count($dropped) === 4, 'same version re-copied: recorded, no drop');
$write('0.9.3', 4000); // a deliberate downgrade runs its own (older) code
ok(CodeCache::check('0.9.3', $main) === 'updated' && $options['wd29_bridge_code']['v'] === '0.9.3', 'downgrade recorded, not taken for stale');
unlink($main);
ok(CodeCache::check('0.9.3', $main) === 'touched', 'unreadable main file never loops on invalidation');
array_map('unlink', glob($dir . '/includes/*')); rmdir($dir . '/includes'); rmdir($dir);
echo "code-cache: $checks checks\n";
}
