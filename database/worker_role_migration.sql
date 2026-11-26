-- ========================================================
-- CivicTrack — Standalone Migration SQL for Worker Role
-- Run this on an existing civictrack_db to add Worker support
-- without dropping existing data.
-- ========================================================

USE `civictrack_db`;

-- 1. Add 'worker' to users.role ENUM and add worker assignment columns
ALTER TABLE `users`
    MODIFY COLUMN `role` ENUM('citizen', 'officer', 'worker', 'admin') NOT NULL DEFAULT 'citizen',
    ADD COLUMN `assigned_area` VARCHAR(120) NULL COMMENT 'Assigned locality/area for field workers' AFTER `dept_id`,
    ADD COLUMN `assigned_category_id` INT NULL COMMENT 'Assigned complaint category for field workers' AFTER `assigned_area`,
    ADD COLUMN `assigned_officer_id` INT NULL COMMENT 'Supervising officer for field workers' AFTER `assigned_category_id`,
    ADD INDEX `idx_user_area` (`assigned_area`),
    ADD INDEX `idx_user_category` (`assigned_category_id`),
    ADD INDEX `idx_user_officer` (`assigned_officer_id`),
    ADD CONSTRAINT `fk_user_assigned_cat` FOREIGN KEY (`assigned_category_id`) REFERENCES `complaint_categories`(`category_id`) ON DELETE SET NULL,
    ADD CONSTRAINT `fk_user_assigned_officer` FOREIGN KEY (`assigned_officer_id`) REFERENCES `users`(`user_id`) ON DELETE SET NULL;

-- 2. Add assigned_worker_id to complaints
ALTER TABLE `complaints`
    ADD COLUMN `assigned_worker_id` INT NULL AFTER `assigned_officer_id`,
    ADD INDEX `idx_comp_worker` (`assigned_worker_id`),
    ADD CONSTRAINT `fk_comp_assigned_worker` FOREIGN KEY (`assigned_worker_id`) REFERENCES `users`(`user_id`) ON DELETE SET NULL;

-- 3. Create worker_reports table (workers reporting work progress to officers)
CREATE TABLE IF NOT EXISTS `worker_reports` (
    `report_id` INT AUTO_INCREMENT PRIMARY KEY,
    `complaint_id` INT NOT NULL,
    `worker_id` INT NOT NULL,
    `officer_id` INT NULL,
    `status_reported` ENUM('In Progress', 'Resolved') NOT NULL,
    `work_summary` TEXT NOT NULL,
    `completion_photo` VARCHAR(255) NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (`complaint_id`) REFERENCES `complaints`(`complaint_id`) ON DELETE CASCADE,
    FOREIGN KEY (`worker_id`) REFERENCES `users`(`user_id`) ON DELETE CASCADE,
    FOREIGN KEY (`officer_id`) REFERENCES `users`(`user_id`) ON DELETE SET NULL,
    INDEX `idx_wr_complaint` (`complaint_id`),
    INDEX `idx_wr_worker` (`worker_id`),
    INDEX `idx_wr_officer` (`officer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
