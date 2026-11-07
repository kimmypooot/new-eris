<?php

/**
 * Prints the session cookie that signs the sample user in, for capture.mjs.
 * Staff normally sign in only through IMIS; this exists for the throwaway
 * screenshot database and refuses to run against any other.
 *
 *   php docs/help-screenshots/login.php <user id>
 */

use App\Models\User;
use App\Support\Security\SessionLimits;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (DB::connection()->getDatabaseName() !== 'eris_help_shots') {
    fwrite(STDERR, "Refusing to run: the database is not eris_help_shots.\n");
    exit(1);
}

$user = User::findOrFail((int) ($argv[1] ?? 0));
$session = $app->make('session')->driver();
$session->setId($session->getId());
$session->start();
$session->put(Auth::guard('web')->getName(), $user->getAuthIdentifier());
$app->make(SessionLimits::class)->start($session);
$session->save();

$name = config('session.cookie');
$value = Crypt::encryptString(CookieValuePrefix::create($name, Crypt::getKey()).$session->getId());

echo json_encode(['name' => $name, 'value' => $value]);
