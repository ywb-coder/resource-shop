-- 2026-11-30 课程配套资料（素材包 / 手册）
-- 用法：mysql -u<user> -p <db> < upgrade_20261130_video_file.sql
-- 说明：lesson_id = 0 表示课程通用资料，>0 表示挂在某一节课下；
--       path 相对项目根，形如 protected/files/course/WB-01-01.zip，
--       由 nginx internal 路径 /__vd/ 在鉴权后经 X-Accel-Redirect 下发。
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `shop_video_file` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `material_id` int unsigned NOT NULL DEFAULT '0' COMMENT '所属课程商品',
  `lesson_id` int unsigned NOT NULL DEFAULT '0' COMMENT '所属课时，0=课程通用',
  `lesson_code` varchar(20) NOT NULL DEFAULT '' COMMENT '课时编号，冗余便于排查',
  `title` varchar(200) NOT NULL DEFAULT '' COMMENT '下载时显示的文件名',
  `path` varchar(500) NOT NULL DEFAULT '' COMMENT 'protected/files/...',
  `ext` varchar(10) NOT NULL DEFAULT '',
  `size` bigint unsigned NOT NULL DEFAULT '0',
  `sort` int NOT NULL DEFAULT '0',
  `status` tinyint(1) NOT NULL DEFAULT '1',
  `create_time` int unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_material_lesson` (`material_id`,`lesson_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='课程配套资料';

-- 目录：protected/files/course/（web 根之外，需 chown www-data:www-data）
-- nginx：location ^~ /__vd/ { internal; alias /var/www/resource-shop/protected/files/; }
