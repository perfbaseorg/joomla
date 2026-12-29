CREATE TABLE IF NOT EXISTS "#__perfbase_traces" (
  "id" bigserial NOT NULL,
  "uuid" varchar(36) NOT NULL,
  "payload" text NOT NULL,
  "extension_version" varchar(64) NOT NULL,
  "wire_version" smallint NOT NULL,
  "created_at" varchar(20) NOT NULL,
  "size" integer NOT NULL,
  "claim" varchar(32),
  "claimed_until" bigint,
  PRIMARY KEY ("id")
);
CREATE INDEX IF NOT EXISTS "#__perfbase_traces_order" ON "#__perfbase_traces" ("created_at", "id");
CREATE INDEX IF NOT EXISTS "#__perfbase_traces_claim" ON "#__perfbase_traces" ("claim");
