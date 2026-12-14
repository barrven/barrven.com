-- Session generation: every admin session records the admin's session_version when it
-- starts, and Guard::current() ends a session whose number no longer matches. Resetting
-- credentials or "Sign out everywhere else" bumps it, so browsers that are already
-- signed in are signed out at their next request, not when their 8 hours run out.

ALTER TABLE admins ADD COLUMN session_version INTEGER NOT NULL DEFAULT 0;
