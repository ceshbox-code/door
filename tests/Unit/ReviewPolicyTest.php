<?php
declare(strict_types=1);

if (!class_exists('App\\Helpers\\ReviewPolicy', false)) {
    require __DIR__ . '/../../app/Helpers/ReviewPolicy.php';
}

use App\Helpers\ReviewPolicy as P;

$ok = static function (bool $c, string $name): void {
    if (!$c) {
        fwrite(STDERR, "FAIL: {$name}\n");
        exit(1);
    }
};

$ok(P::canReview(true, false, 1, null, null), 'директор: работа без двери');
$ok(P::canReview(true, false, 1, 5, 7), 'директор: работа, назначенная менеджеру');
$ok(P::canReview(false, true, 7, 5, 7), 'менеджер: своя');
$ok(!P::canReview(false, true, 8, 5, 7), 'менеджер: чужая');
$ok(!P::canReview(false, true, 7, 5, null), 'менеджер: не назначена');
$ok(!P::canReview(false, true, 7, null, 7), 'менеджер: без двери');
$ok(!P::canReview(false, false, 7, 5, 7), 'мастер не принимает');
$ok(P::pickManager([7], null, 5) === 7, 'единственный менеджер');
$ok(P::pickManager([7, 8], 8, 5) === 8, 'выбранный');
$ok(P::pickManager([7, 8], null, 5) === null, 'без выбора из нескольких — директор');
$ok(P::pickManager([7], 8, 5) === null, 'отключённый не подменяется');
$ok(P::pickManager([], 7, 5) === null, 'менеджеров нет');
$ok(P::pickManager([7], 7, null) === null, 'без двери');
echo "ReviewPolicy: OK\n";
