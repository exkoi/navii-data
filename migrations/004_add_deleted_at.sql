-- ナビイから消えたこと（E-0109）を確認した日時。実際に消えた日ではなく、クロールで気づいた日時。
-- 一覧に再び現れたら NULL に戻す。
ALTER TABLE facilities ADD COLUMN deleted_at TEXT;
