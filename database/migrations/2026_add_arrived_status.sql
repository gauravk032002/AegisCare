-- ============================================================================
-- Migration: Add 'Arrived' to appointments.status ENUM
-- Safe & non-destructive: preserves all existing rows and defaults.
-- ============================================================================

USE `hms_db`;

ALTER TABLE `appointments`
  MODIFY COLUMN `status` ENUM('Scheduled','Arrived','Completed','Cancelled')
  NOT NULL DEFAULT 'Scheduled';
