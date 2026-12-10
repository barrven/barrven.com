-- The name a file had on the uploader's device, shown in the media viewer.
-- Files uploaded before this have none (NULL) and show no name.

ALTER TABLE list_files ADD COLUMN original_name VARCHAR(255);
