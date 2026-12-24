-- hilos-framework: {"format":1,"kind":"change","units":["analytics"],"parts":[{"changeId":"20261224083805967413_HIL-2743_action_actor","unit":"analytics","upSha256":"34cb55f090dadc70fe5facb222609b445d7dfc8e50bc0afce9b227e8061b24ff","downSha256":"49dcd1f5610123b318842a42c3b9ae9cb2014b044cb136a1391effa487d315a4"}],"upSha256":"34cb55f090dadc70fe5facb222609b445d7dfc8e50bc0afce9b227e8061b24ff","downSha256":"49dcd1f5610123b318842a42c3b9ae9cb2014b044cb136a1391effa487d315a4"}
ALTER TABLE `hilos_analytics_person_event`
    DROP KEY `uk_ha_person_event_action_key`,
    DROP COLUMN `action_key`;

ALTER TABLE `hilos_analytics_user_action`
    DROP KEY `idx_ha_user_action_page_key`,
    DROP COLUMN `page_key`;

DROP TABLE `hilos_analytics_user_action_actor`;
