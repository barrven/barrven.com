# Plan

## Done

- [x] Port the quiz feature out of `venabar.com-MVC` as a standalone app, later wired in as `modules/quiz`.
- [x] Copy the Core 1 transcripts, manifests, prompt, schema and canned response.
- [x] Fix the original's path traversal, `\<history>` typo, submit-with-no-selection
  crash and missing-`.env` exception.
- [x] Dependency-free test runner (`tests/run.php`) and a manual browser check of both pages.
- [x] Stats in localStorage: quizzes, answered, correct, thumbs up/down, flag for review.
- [x] Rate limit live calls: per visitor per hour, plus a global daily cap.
- [x] Wire into the site as `modules/quiz`: shared layout and tokens, CSRF-aware API
  call, card on `/projects`.

## Next

Carried over from the original `todo.md`, roughly in priority order.

1. **Better questions.** Use the course name and description in the prompt (the
   manifests have them but they are mostly empty). Try less transcript and more
   variety. Consider a "quiz mode" that omits the transcript.
2. **Fill in Core 2.** Add the manifest sections and transcripts.
3. **Server-side stats.** Local stats exist (localStorage). Moving them to SQLite would
   need an identity first, and would let stats follow you across devices.
4. **Accounts.** Only if stats should persist across devices (see 3).
5. **Follow-up questions** about the current question (chat).
6. **Upload a document** and be quizzed on it. Needs upload validation and size limits.
7. **Course generation** from a described goal.

## Open questions

- Are 30/hour per visitor and 300/day overall the right limits? Check
  `storage/db/quiz.sqlite` after a while to see real usage.
- Which provider and model should be the default? Compare question quality and
  cost for `gpt-4o-mini` and `claude-haiku-5-5` on the same lessons.
- Add more providers (Gemini, or any OpenAI-compatible endpoint with a base URL)?
- Should the quiz link appear in the main nav, or stay under Projects only?
