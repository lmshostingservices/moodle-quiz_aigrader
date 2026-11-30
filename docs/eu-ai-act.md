# AI Essay Grader and the EU AI Act

Provider: LMS Hosting Services. Component: `quiz_aigrader`. Written for release 5.0.7.

This is the provider's own technical analysis of how the plugin sits against Regulation
(EU) 2024/1689. It is not legal advice. Every statement about what the software does was
checked against the code in this release; where something is not built yet, it says so.

## 1. Classification

| Use | Classification | Why |
|---|---|---|
| Suggesting a mark and feedback for an essay question, which an assessor approves into the gradebook | **High risk**, Annex III 3(b) | It evaluates learning outcomes and the output counts towards a recorded result |
| Per-criterion breakdown shown to the assessor | High risk, part of the same system | It drives the suggested mark |
| Feedback shown to the learner after approval | High risk, same system; Article 50 transparency also applies | The learner receives AI-derived content |
| Grading statistics for managers | Not separately classified | Reporting on decisions already made |

Human review does not take the system out of Annex III (Commission draft guidance, May 2026),
and the Article 6(3) exemptions are not relied on here. Emotion recognition of learners is
prohibited under Article 5 and the plugin does not do it.

## 2. Dates that matter

| Duty | From |
|---|---|
| Prohibitions and AI literacy (Art 4) | February 2025 |
| Article 50 transparency | 2 August 2026 |
| Machine-readable marking for systems already on the market (Art 50(2)) | 2 December 2026 |
| Annex III high-risk duties | **2 December 2027** |

## 3. Who owes what

**The provider (LMS Hosting Services)**: risk management (Art 9), data governance (10),
technical documentation (11 and Annex IV), logging by design (12), instructions for use (13),
human oversight by design (14), accuracy, robustness and cybersecurity (15), quality
management (17), conformity assessment by internal control (43, Annex VI), declaration of
conformity (47), CE marking (48), EU database registration (49), post-market monitoring (72)
and serious incident reporting (73).

**The deployer (the RTO, college or school running it)**: use it per the instructions and
with competent oversight staff, make sure input data is relevant, monitor it and suspend it
if something looks wrong and tell the provider, keep the logs for at least six months
(Art 26), carry out a fundamental rights impact assessment if a public body (Art 27), and
tell the people affected (Art 26(11)). Learners may ask for an explanation of a decision
(Art 86).

## 4. What is built, and which duty it supports

| Duty | Article | In the plugin |
|---|---|---|
| Nothing reaches a record without a person | 14 | `manual_grade()` and the gradebook write both sit inside the `approve` action. An AI suggestion alone changes no record |
| The approver can change it first | 14 | The mark and feedback are editable before approval; `markchanged` and `feedbackchanged` record whether they were |
| Guard against rubber-stamping | 14(4)(b) | **Minimum review time** with a countdown on the approve button; `reviewseconds` is stored on every decision |
| Reasons the reviewer can read | 14(4)(c), 86 | Per-criterion breakdown with the criteria named, plus the feedback the learner will receive |
| Control over the input | 26(4) | Criteria are read from the question's own marking guidance; an assessor may confirm them, and `criteriasource` and `graderinfohash` record what was used |
| Stop using the AI, keep assessing | 26(5) | **Pause AI marking across this site** (new in 5.0.7). No new suggestions are requested and no credit is spent; assessors carry on by hand |
| Evidence of real oversight | 14, 26(5) | `aimark` beside `finalmark` and `aifeedback` beside `finalfeedback`, so the proportion of AI output a person changed can be measured |
| Decision log | 12, 26(6) | `quiz_aigrader_decisions`: learner, assessor, AI mark, final mark, both feedback texts, criteria met, criteria source, model or prompt version, request id, review seconds, human-review flag, the assessor's stated reason, and the time |
| Acknowledgement on long attempt runs | 14 | `humanreview_attempt_threshold`: approving asks the assessor for a reason, stored on the decision |
| Telling the learner | 26(11), 50 | Notification to the learner when their work has been marked and approved, on by default; 5.0.7 also says so in the queue when it is switched off |
| Holding one version of the grading rules | 15, 26 | **Pin the grading rules to one version** (new in 5.0.7), with a mismatch reported on the card. Empty by default; needs service support to take effect |
| Data minimisation | GDPR | The grading service receives the question, the learner's answer, the marks, the marking guidance and attempt context. **No learner name, username or email is sent.** Declared through the Moodle privacy API as an external location |

## 5. Still outstanding for the provider

These are not built and should not be described to a customer as if they were.

1. **The grading service does not yet honour a version pin.** From 5.0.7 a site can name the
   version of the grading rules it wants, the plugin sends it, and a reply naming a different
   version is reported on the card and kept on the decision record. The service side is not
   built: until it is, the rules can still change for every site at once. This works against
   Article 15 (the accuracy claims describe a system whose behaviour can change without
   notice), against a deployer's Article 26 duty to monitor and suspend, and a change to the
   grading rules may amount to a substantial modification under Article 43. **This is the
   largest open item, and it is provider work, not plugin work.**
2. Technical documentation to Annex IV, and the Article 13 instructions for use as a
   published document.
3. Risk management file (Art 9) and quality management system (Art 17).
4. Conformity assessment, declaration, CE marking and EU database registration (Arts 43,
   47, 48, 49), before 2 December 2027.
5. Post-market monitoring plan and serious incident procedure (Arts 72, 73).
6. Known-limits statement, including second-language and dialect effects on written answers.
7. An AI-literacy panel in the interface (Art 4).

## 6. Instructions for use (draft)

**Intended purpose.** To suggest a mark and written feedback for an essay-type quiz question
in Moodle, against marking guidance the question's author wrote, for an assessor to review,
change if needed, and approve.

**Not intended for.** Deciding admission or progression; marking without review; proctoring
or any monitoring of behaviour; any inference about a learner's emotions; or as the sole
basis for a competency decision.

**Known limits.** Marking guidance written as free text may be read imperfectly, which is
why the card says where the criteria came from. Answers by learners writing in an additional
language, or in strong dialect, may be marked less consistently. The AI does not know the
learner, the unit of competency, or anything outside what is sent with the request.

**Human oversight.** Every suggestion must be read before approval. Set a minimum review time.
Where the card says the criteria could not be read exactly, check the breakdown before
approving. Where the breakdown carries confirmed criteria, the name of the person who
confirmed them is shown.

**How to suspend.** Site administration, plugins, quiz reports, AI Essay Grader: tick
**Pause AI marking across this site**. Assessors can continue marking by hand. Tell the
provider why.

**Logs.** Decisions are kept in `quiz_aigrader_decisions` for as long as the site keeps them.
Deployers should retain them for at least six months (Art 26(6)).

**Telling learners.** Leave learner notifications on, and tell learners in your assessment
information that AI assists marking and that a named assessor approves every result.

## 7. Sources

Regulation (EU) 2024/1689 (EUR-Lex); Regulation (EU) 2026/1744 (Digital Omnibus on AI, in
force 27 July 2026); Commission draft guidelines on high-risk classification (19 May 2026);
Commission guidance on Article 50 transparency and on AI literacy; the AI Act Service Desk.
Re-check these before relying on this document: the dates and guidance move.
