-- 068: per-domain AI-crawler block. 1 = the vhost answers 403 to known AI
-- crawler User-Agents (GPTBot, ClaudeBot, Perplexity, CCBot, Bytespider …).
-- vhost-aiblock.sh writes the managed AIBLOCK block and records this flag;
-- vhost-add.sh carries the block on every re-render, like NOEXEC.
ALTER TABLE domains ADD COLUMN IF NOT EXISTS ai_block TINYINT(1) NOT NULL DEFAULT 0;
