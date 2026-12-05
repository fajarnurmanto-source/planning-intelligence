<?php
declare(strict_types=1);
// Isolated HTTP QA router: absolute paths, deterministic bootstrap, no production entry point.
if(getenv('GITHUB_ACTIONS')!=='true'||getenv('APP_ENV')!=='testing'||getenv('PI_R93_CI_ORIGIN')!=='http://127.0.0.1:19893'){
    http_response_code(403);exit;
}
$public=realpath(__DIR__.'/../laravel/public');
$uri=rawurldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH)??'/');
$file=realpath($public.$uri);
if($file!==false&&str_starts_with($file,$public.DIRECTORY_SEPARATOR)&&is_file($file)&&pathinfo($file,PATHINFO_EXTENSION)!=='php')return false;
// php -S uses a new request bootstrap; explicitly keep CLI and HTTP storage/env identical.
chdir($public);
require $public.'/index.php';
