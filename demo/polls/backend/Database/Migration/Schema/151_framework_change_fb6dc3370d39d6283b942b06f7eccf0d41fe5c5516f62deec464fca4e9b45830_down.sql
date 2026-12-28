-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261227121505304355_HIL-2748_visit_master","unit":"analytics","upSha256":"9720e85b1bd5c877256fa357948f183bd60a2b1a677caab9887a07eb3fb5d7e2","downSha256":"9db27b5e02803aa005695c1e3fec8c6b3e5ab82d98df2fe197eb7124679161f9"}],"upSha256":"9720e85b1bd5c877256fa357948f183bd60a2b1a677caab9887a07eb3fb5d7e2","downSha256":"9db27b5e02803aa005695c1e3fec8c6b3e5ab82d98df2fe197eb7124679161f9"}
ALTER TABLE `hilos_analytics_visit_head`
    DROP COLUMN `master_start`;
