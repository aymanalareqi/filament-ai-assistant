# Admin guide

[Documentation home](../README.md)

Use the floating **Open AI assistant** button in your panel. What you can ask about depends on the panel, your permissions, and which features your application has enabled.

| What you want to do | Example message |
| --- | --- |
| Find a record | “Find order 1042.” |
| Browse a resource | “List the products.” Then ask for the next page. |
| Ask about the open record | “Which actions can I review for this record?” |
| Count or summarize records | “How many orders were created this month?” |
| Prepare a change | “Draft a shorter description for this product.” |
| Review an enabled bulk action | Check the specific rows, then ask “Prepare to publish these checked products.” |

## Find and browse records

On a resource list, an unqualified name, code, or ID is treated as a search in that resource. Name the other resource if you want to switch. Browsing needs no search term and no checked rows. The assistant reports visible records in pages. Ask for the next page or open the native table to browse further. Browsing in chat uses the resource query and record policies, not the table's currently selected filters or sort order. Name any supported reporting filters in your question.

If a request needs one record but several match, select the intended record from the chat buttons or cancel the request. A browse request can show multiple matches without asking you to choose.

On a standard edit or view page, the current record can be attached to the next message. Use **Detach** if the question is unrelated. On a resource list, exactly one checked row can identify “this record” for that message. If several rows are checked and your question targets one, specify which one. The assistant does not treat a record from an earlier page as the current record.

## Review a create or edit draft

1. Ask for a new record draft or state exactly what to change for an existing record.
2. Check the proposed values. By default, select **Review draft** to open the native form.
3. In the native Filament form, edit the proposal and complete any required inputs. In native mode, nothing is written until you submit that form successfully.

If your panel enables [execution from chat](chat-execution.md), an eligible draft offers **Confirm and save**. A registered price edit shows the current and proposed values plus approved product details. If the button is absent, use **Review draft**. Typing “yes” does not save.

Standard create and edit pages support eligible text inputs, textareas, numeric inputs, date/time inputs, toggles, HTML-mode rich text, and non-relationship single selects. The assistant can stage [eligible uploads](attachments.md) and fill [configured relationships](configuration.md#resolve-a-named-relationship-in-a-native-draft) for native review. Complete other inputs in the form. A resource with modal-only create or edit does not expose a standard form draft, though it may expose a separately configured native action for review.

Drafts expire after 30 minutes and are bound to the current session and target. If someone changed the record since the draft was prepared, reload the record and ask for a fresh draft.

## Review a native action

1. For a record action, identify the record. For a bulk action, check the exact rows in the resource's table before sending your message. The plugin supports up to 100 explicitly selected rows and never interprets “select all results” as a bulk target. A lower table limit can apply.
2. Ask for the action. If multiple actions fit, choose the intended one or answer the clarification. Choosing an option does not confirm or execute it.
3. Use **Review action** for the native dialog. If the chat offers direct confirmation, review the exact action and target before clicking it. Supported deletions have a separate **Confirm deletion** button.

The proposal uses the targets captured when you sent the request. If the records, selection, or permissions are no longer valid, prepare a fresh proposal. Like form drafts, proposals expire after 30 minutes and require the original session. If no action can be reviewed in chat, use the panel's normal workflow.

## Manage saved chats

- **New chat** starts an empty thread without deleting the current one. An empty thread is saved after its first completed exchange.
- **Chat history** lists saved threads for your account in this panel and tenant. Select any thread to resume it and use **Show earlier messages** for older turns.
- **Delete chat** removes the selected thread and its saved messages after confirmation. It does not undo any form saves, native actions, or activity entries.
- If another tab updates the same thread, reopen it from history before continuing. The assistant will not overwrite the newer turn.

Saved history does not renew a draft or action proposal. If you return after a session ended or a review expired, ask for a new one.
