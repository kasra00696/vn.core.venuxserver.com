<?php
require_once __DIR__.'/../includes/sso_reports.php';
$fresh->beginTransaction();
try {
    $fresh->exec("CREATE TEMPORARY TABLE digits (n INT PRIMARY KEY)");
    $fresh->exec('INSERT INTO digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
    $fresh->exec("INSERT INTO users(uuid,username,password_hash,display_name)
        SELECT UUID(),CONCAT('load-',a.n,b.n,c.n,d.n),'fixture','Fixture'
        FROM digits a CROSS JOIN digits b CROSS JOIN digits c CROSS JOIN digits d");
    $fresh->exec("INSERT INTO user_tokens(user_id,token,expires_at)
        SELECT id,CONCAT('fixture-',uuid),NOW()+INTERVAL 1 DAY FROM users WHERE username LIKE 'load-%'");
    $fresh->exec("INSERT INTO sso_access(token_id,client_id,scopes)
        SELECT id,'bulk','' FROM user_tokens WHERE token LIKE 'fixture-%'");
    $fresh->exec("INSERT INTO sso_events(request_id,client_id,user_id,event,outcome)
        SELECT LEFT(uuid,24),'bulk',id,'login','ok' FROM users WHERE username LIKE 'load-%'");
    foreach (['sessions','events'] as $view) {
        $started = hrtime(true);
        [$page,$prev,$next] = ssoReportPage($fresh,$view,'bulk','','',0,false);
        expect(count($page)===25 && !$prev && $next,'Unexpected first page');
        [$older] = ssoReportPage($fresh,$view,'bulk','','',$page[24]['id'],false);
        expect($older[0]['id']<$page[24]['id'],'Overlapping page');
        [$back] = ssoReportPage($fresh,$view,'bulk','','',$older[0]['id'],true);
        expect($back===$page,'Previous page mismatch');
        [$match] = ssoReportPage($fresh,$view,'bulk',(string)$page[5]['user_id'],'',0,false);
        expect(count($match)===1,'Incorrect report filter');
        echo $view.' on 10,000 users, four queries: '.round((hrtime(true)-$started)/1e6,2)." ms\n";
    }
} finally {
    $fresh->rollBack();
}
