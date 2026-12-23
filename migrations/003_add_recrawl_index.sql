-- 再クロールで「取得が古い順」に選ぶためのインデックス。
-- last_scraped_at は巨大な html BLOB より後ろの列なので、無いと毎回DB全体を読むことになる。
CREATE INDEX IF NOT EXISTS idx_facilities_recrawl ON facilities(status, last_scraped_at);
