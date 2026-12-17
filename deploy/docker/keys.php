<?php

// MySQL 和应用使用不同的卷，应用不能读取数据库 root 密码。
$env = '/app/keys/.env';
$user = '/app/dbkeys/user';
$root = '/app/dbkeys/root';

if (! file_exists($env) && ! file_exists($user) && ! file_exists($root)) {
    $password = bin2hex(random_bytes(32));
    $key = base64_encode(random_bytes(32));
    umask(0022); // MySQL 以自己的用户读取只读卷。
    file_put_contents($root, bin2hex(random_bytes(32)));
    file_put_contents($user, $password);
    umask(0077);
    file_put_contents($env, "APP_KEY=base64:$key\nDB_PASSWORD=$password\n");
}

if (! is_readable($env) || ! is_readable($user) || ! is_readable($root)
    || filesize($root) !== 64 || filesize($user) !== 64
    || ! preg_match('/^APP_KEY=base64:[A-Za-z0-9+\/]{43}=\nDB_PASSWORD=([a-f0-9]{64})\n$/D', file_get_contents($env), $matches)
    || ! hash_equals(file_get_contents($user), $matches[1])) {
    fwrite(STDERR, "密钥卷缺失或不匹配，请从同一份备份恢复。\n");
    exit(1);
}
