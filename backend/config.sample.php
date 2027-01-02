<?php
// 部署时把本文件复制为 config.php，填上 Serv00 面板里建的 MySQL 信息。
// config.php 含密码，不要提交到 GitHub（.gitignore 已忽略）。
return [
    // Serv00 的 MySQL 主机名形如 mysql3.serv00.com（数字看你的服务器编号）
    'db_host' => 'mysqlX.serv00.com',
    'db_name' => '你的用户名_blog',
    'db_user' => '你的用户名_blog',
    'db_pass' => '建数据库时设的密码',
    // 管理口令：删留言/审核留言时用，自己编一串长的，别和任何密码相同
    'admin_token' => '改成一串随机长字符串',
    // 给访客指纹加盐，同样自己编一串
    'salt' => '改成另一串随机字符串',
    // 允许跨域调用接口的博客地址（CORS 白名单）
    'allowed_origins' => [
        'https://felix-blog.pages.dev',
        'http://localhost:4321',
    ],
];
