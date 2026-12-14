-- 004: the optional "How did you hear about us?" answer a client gives at sign-up (a fixed list, see Api/Router).
ALTER TABLE users ADD COLUMN heard_from VARCHAR(20) NULL;
