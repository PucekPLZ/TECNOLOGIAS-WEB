USE optica;
CREATE TABLE IF NOT EXISTS shop_settings (
  id INT PRIMARY KEY,
  open_hour INT NOT NULL,
  close_hour INT NOT NULL,
  max_days INT NOT NULL,
  approve_reviews TINYINT NOT NULL
) ENGINE=InnoDB;
INSERT IGNORE INTO shop_settings VALUES (1,10,20,60,1);
