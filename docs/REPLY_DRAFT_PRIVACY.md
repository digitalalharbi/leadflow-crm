# AI reply draft — what the model is shown (owner decision)

`POST /leads/{uuid}/reply-draft` asks an AI model to write a reply. What the model is shown is one setting,
`REPLY_DRAFT_PAYLOAD` (`config('platform.reply_draft_payload')`):

| value | what leaves Mohtam | status |
|---|---|---|
| `conversation` (default) | the last 20 messages, each cut to 1000 characters with phone numbers and addresses masked, the customer's first name, the project name, the stage | **the current behaviour, kept until the owner decides** |
| `aggregate` | the stage, the channel, the language, how many messages each side wrote, hours since the customer last wrote: whole numbers and fixed words only | prepared, **not enabled** |

In `aggregate` mode the model is not given a name or a message. It writes a generic reply with `{{name}}` and `{{agent}}`,
and Mohtam fills them in afterwards (`TemplateRenderer`), so the customer's name never goes out. A value that is not a
whole number or a fixed word is refused before anything is sent. The saved-message drafts (`/template-reply`,
`docs/TEMPLATE_REPLIES.md`) use no model at all.

To switch: set `REPLY_DRAFT_PAYLOAD=aggregate` on the server and release; set it back to undo. After the model-privacy
guard (`ModelPayloadGuard`, #974) is on `develop`, every brain call is also checked by it.
