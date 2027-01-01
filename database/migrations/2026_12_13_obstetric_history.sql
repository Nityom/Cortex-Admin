ALTER TABLE `prescriptions` ADD COLUMN IF NOT EXISTS `obstetric_history` TEXT NULL AFTER `findings`;
ALTER TABLE `clinical_templates` ADD COLUMN IF NOT EXISTS `obstetric_history` TEXT NULL AFTER `findings`;
