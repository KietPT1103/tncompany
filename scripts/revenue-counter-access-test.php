<?php
require __DIR__ . '/../public/api/_lib/revenue_access.php';
function counter_check(bool $value, string $message): void { if (!$value) throw new RuntimeException($message); }
$p = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
revenue_access_schema($p);
$master = revenue_access_generate($p, 'Master-123');
$masterToken = revenue_access_unlock($p, $master, 'master', 1000);
$a = revenue_access_generate_counter($p, 'tnservice', 'a', 'Counter-A-123');
$b = revenue_access_generate_counter($p, 'tnservice', 'b', 'Counter-B-123');
$ta = revenue_access_unlock($p, $a, 'a', 1000);
$tb = revenue_access_unlock($p, $b, 'b', 1000);
counter_check(revenue_access_valid($p, $ta), 'Counter token accepted');
counter_check(revenue_access_scope($p, $ta) === ['source' => 'tnservice', 'store' => 'a'], 'Token bound to counter A');
counter_check(revenue_access_scope($p, $masterToken) === null, 'Master keeps unrestricted scope');
counter_check(revenue_access_filter($p, $ta, 'tnservice', 'all') === ['tnservice', 'a'], 'All defaults to authorized counter');
foreach ([['tnservice', 'b'], ['mohomestay', 'all']] as [$source, $store]) {
    try { revenue_access_filter($p, $ta, $source, $store); throw new Exception('Cross-counter request accepted'); }
    catch (RuntimeException $e) { counter_check($e->getCode() === 403, 'Cross-counter request forbidden'); }
}
try { revenue_access_generate_counter($p, 'tnservice', 'b', $master); throw new Exception('Duplicate code accepted'); }
catch (InvalidArgumentException $e) {}
revenue_access_generate_counter($p, 'tnservice', 'a', 'New-Counter-A');
counter_check(!revenue_access_valid($p, $ta), 'Rotation revokes old counter sessions');
counter_check(revenue_access_valid($p, $tb) && revenue_access_valid($p, $masterToken), 'Other counters and master unaffected');
revenue_access_generate($p, 'Replacement-Master');
counter_check(revenue_access_valid($p, $tb), 'Master rotation preserves counter sessions');
$mo = revenue_access_generate_counter($p, 'mohomestay', 'all');
$moToken = revenue_access_unlock($p, $mo, 'mo', 1000);
counter_check(revenue_access_scope($p, $moToken) === ['source' => 'mohomestay', 'store' => 'all'], 'MoHomestay code is scoped');
counter_check(revenue_access_filter($p, $moToken, 'mohomestay', 'all') === ['mohomestay', 'all'], 'MoHomestay scope accepted');
try { revenue_access_filter($p, $moToken, 'tnservice', 'all'); throw new Exception('Mo code exposes TN'); }
catch (RuntimeException $e) { counter_check($e->getCode() === 403, 'Mo code cannot access TN'); }
revenue_access_revoke_counter($p, 'tnservice', 'b');
counter_check(!revenue_access_valid($p, $tb), 'Revocation locks remembered sessions');
try { revenue_access_unlock($p, $b, 'revoked', 1000); throw new Exception('Revoked code accepted'); }
catch (RuntimeException $e) { counter_check($e->getCode() === 403, 'Revoked code denied'); }
try { revenue_access_scope($p, $tb); throw new Exception('Revoked token becomes master'); }
catch (RuntimeException $e) { counter_check($e->getCode() === 403, 'Revoked token never becomes unrestricted'); }
$link = revenue_access_generate_counter($p, 'tnservice', 'a', null, true);
$linked = revenue_access_unlock_link($p, $link, 'counter-link', 1000);
counter_check(revenue_access_scope($p, $linked) === ['source' => 'tnservice', 'store' => 'a'], 'Link opens selected counter without code');
revenue_access_generate($p, 'Another-Master');
counter_check(revenue_access_valid($p, $linked), 'Master rotation preserves counter link sessions');
$replacement = revenue_access_generate_counter($p, 'tnservice', 'a', null, true);
counter_check(!revenue_access_valid($p, $linked), 'Replacing link revokes old sessions');
try { revenue_access_unlock_link($p, $link, 'old-link', 1000); throw new Exception('Old link accepted'); }
catch (RuntimeException $e) { counter_check($e->getCode() === 403, 'Old link denied'); }
$newToken = revenue_access_unlock_link($p, $replacement, 'replacement', 1000);
revenue_access_revoke_counter($p, 'tnservice', 'a');
counter_check(!revenue_access_valid($p, $newToken), 'Revoking counter revokes link sessions');
try { revenue_access_unlock_link($p, $replacement, 'revoked-link', 1000); throw new Exception('Revoked link accepted'); }
catch (RuntimeException $e) { counter_check($e->getCode() === 403, 'Revoked link denied'); }
$mo2 = revenue_access_generate_counter($p, 'mohomestay', 'branch-2', null, true);
$token2 = revenue_access_unlock_link($p, $mo2, 'mo2-link', 1000);
counter_check(revenue_access_filter($p, $token2, 'mohomestay', 'all') === ['mohomestay', 'branch-2'], 'Branch 2 link stays scoped');
echo "Revenue counter access: PASS\n";
