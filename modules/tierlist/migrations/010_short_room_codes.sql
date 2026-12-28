-- Room codes are now 4 digits. Give existing rooms one too, so none is left unreachable:
-- 7919 shares no factor with 10000, so ids up to 10000 apart never get the same code.
UPDATE showdowns SET room_code = printf('%04d', (showdown_id * 7919) % 10000);
