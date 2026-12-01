-- Add the active local BGBH admin account without changing other users.
INSERT INTO users (name,email,password,phone,address,image,role,is_active,created_at)
VALUES ('Rifqi Alamsyah','admin@umkm.test','$2y$10$XnMYeDHSJ7/Dwli31HTPpOBISnAW8ak3IDubMVAHlHMyENJ1Tb9kO','089638117081',NULL,NULL,'admin',1,NOW())
ON DUPLICATE KEY UPDATE
name=VALUES(name), password=VALUES(password), phone=VALUES(phone),
address=VALUES(address), image=VALUES(image), role='admin', is_active=1;