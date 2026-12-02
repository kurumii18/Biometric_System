<?php
/**
 * Idempotently seed the section-level Grade 11–12 trimester curriculum from
 * Maruhat's supplied CP Term 1–3 class programmes. Run with --apply.
 */
require_once __DIR__ . '/../config/db_conn.php';
require_once __DIR__ . '/../includes/shs-term-schema.php';

$apply = in_array('--apply', $argv ?? [], true);
ensureShsTermSchema($conn);
$setting = $conn->query("SELECT ACTIVE_SCHOOL_YEAR FROM school_year_settings WHERE ID=1")->fetch_assoc();
$year = (string) ($setting['ACTIVE_SCHOOL_YEAR'] ?? '');
if (!preg_match('/^\d{4}-\d{4}$/', $year)) exit("Active school year is not configured.\n");

$core = ['Effective Communication / Mabisang Komunikasyon','General Mathematics','General Science','Life and Career Skills','Pag-aaral ng Kasaysayan at Lipunang Pilipino'];
$curriculum = [
    [11,'Academic','Kepler',[1=>array_merge($core,['Chemistry 1']),2=>array_merge($core,['Chemistry 2']),3=>array_merge($core,['Pre-Calculus'])]],
    [11,'Academic','Smith',[1=>array_merge($core,['Introduction to Organization and Management']),2=>array_merge($core,['Business 1']),3=>array_merge($core,['Contemporary Marketing'])]],
    [11,'Techpro','Carver',[1=>array_merge($core,['Agricultural Crop Production']),2=>array_merge($core,['Agricultural Crop Production']),3=>array_merge($core,['Agricultural Crop Production'])]],
    [11,'Techpro','Prescott',[1=>array_merge($core,['Bakery Operation']),2=>array_merge($core,['Bakery Operation']),3=>array_merge($core,['Bakery Operation'])]],
    [12,'Academic','Pythagoras',[1=>['Research 1','Introduction to Philosophy','Entrepreneurship','Business 2'],2=>['Research 2','Design and Innovation','Finite Math','Business 3'],3=>['Work Immersion']]],
    [12,'Techpro','Hilton',[1=>['Events Management'],2=>['House Keeping'],3=>['Work Immersion']]],
    [12,'Techpro','Burbank',[1=>['Computer System Servicing'],2=>['Food and Beverage'],3=>['Work Immersion']]],
];
$count = 0;
foreach ($curriculum as [$grade,$strand,$section,$terms]) foreach ($terms as $term => $subjects) $count += count($subjects);
if (!$apply) exit("Would seed {$count} trimester curriculum records for {$year}. Re-run with --apply.\n");
$stmt = $conn->prepare('INSERT IGNORE INTO shs_term_subjects (SCHOOL_YEAR,GRADE,STRAND,SECTION,TERM,SUBJECT) VALUES (?,?,?,?,?,?)');
foreach ($curriculum as [$grade,$strand,$section,$terms]) foreach ($terms as $term => $subjects) foreach ($subjects as $subject) {
    $stmt->bind_param('sissis', $year, $grade, $strand, $section, $term, $subject);
    $stmt->execute();
}
echo "Seeded or verified {$count} Grade 11–12 trimester curriculum records for {$year}.\n";
