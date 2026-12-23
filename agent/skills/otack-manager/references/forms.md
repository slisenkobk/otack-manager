# Creating and changing forms and quizzes

A form is public at its `url` the moment it is created. So show the user the
title, every question with its options, the promo code and the language, and
create it only after a yes. The answer carries `url`: give it to the user.

```
{{OTACK_MANAGER}} form-create <<'JSON'
{
  "title": "Get 20% off",
  "kind": "quiz",
  "locale": "en",
  "steps": [
    {"id": "s1", "title": "Your business", "required": true},
    {"id": "s2", "title": "Contacts", "contact": true, "note": "One code per customer."}
  ],
  "fields": [
    {"key": "goods", "type": "radio", "label": "What do you sell?", "required": true,
     "options": ["Clothes", "Other"], "step": "s1"},
    {"key": "goods_other", "type": "text", "label": "What exactly?", "step": "s1",
     "show_if": {"field": "goods", "option": "Other"}}
  ],
  "promo_code": "HELLO20",
  "promo_label": "Your promo code",
  "success_message": "Thank you!"
}
JSON
```

- `kind`: `form` (default) or `quiz`. A quiz always has steps and ends with
  the contact step; `name`, `email`, `phone` are added to it by the server.
- A form without `steps` is one page; its fields have no `step`.
- Field types: `text textarea email phone number select radio checkbox`; the
  last three need `options`.
- `show_if` points to a choice question above on the same step.
- `locale`: `en`, `uk`, `pl` — the language of the buttons and hints.
- `project_id` with `"auto_create_task": true` turns each submission into a
  task of that project.
- Nothing is shown below the form unless `footer` says so, e.g.
  `{"show_email": true, "email": "…"}`.
- `"embed_domains": ["example.com"]`: sites that may show the form in an
  iframe, subdomains included; `localhost` for tests. Without it no other site
  can; the direct link always works.

`form-update <id>` keeps the keys that are not sent. `fields`, `steps` and
`embed_domains` are replaced whole: take them from `form <id>`, edit, send the
full list. Keep the `key` of an existing question, its stored answers live
under it.

A 422 names the broken part (`fields[1].show_if: unknown_field`) and saves
nothing. Deleting a form and replacing its link are done in the web UI.
