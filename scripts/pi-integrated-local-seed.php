<?php
declare(strict_types=1);
// Disposable qualification account only. Never import owner credentials/sessions.
$repo=dirname(__DIR__);
$root=realpath((string)getenv('PI_INTEGRATED_QUALIFICATION_ROOT'));
$allowed=realpath($repo.'/qualification/integrated-20261128');
$db=realpath((string)getenv('DB_DATABASE'));
if(PHP_SAPI!=='cli'||getenv('APP_ENV')!=='testing'||!$root||!$allowed
    ||str_replace('\\','/',$root)!==str_replace('\\','/',$allowed)
    ||!$db||!preg_match('~^'.preg_quote(str_replace('\\','/',$root),'~').'/positive-[0-9TZ.-]+/runtime/qualification\.sqlite$~D',str_replace('\\','/',$db))
    ||getenv('DB_CONNECTION')!=='sqlite')throw new RuntimeException('PI_INTEGRATED_ISOLATION_HOLD');
$password=stream_get_contents(STDIN);
if(strlen($password)<32||strlen($password)>128)throw new RuntimeException('PI_INTEGRATED_FIXTURE_INPUT_HOLD');
require $repo.'/laravel/vendor/autoload.php';
$app=require $repo.'/laravel/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!$app->environment('testing')||realpath((string)config('database.connections.sqlite.database'))!==$db
    ||\App\Models\User::query()->exists())throw new RuntimeException('PI_INTEGRATED_EMPTY_TEST_DATABASE_REQUIRED');
\App\Models\User::query()->create(['name'=>'Disposable Integrated Qualification','username'=>'pi_integrated_fixture',
    'email'=>'pi-integrated@example.invalid','password'=>$password,'tenant_id'=>'ID-DIY-YOG','role'=>'institution_admin']);
echo "PI_INTEGRATED_DISPOSABLE_ACCOUNT_READY\n";
