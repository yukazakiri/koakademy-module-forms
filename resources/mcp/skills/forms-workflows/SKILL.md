---
name: forms-workflows
description: Role-scoped workflow for KoAkademy Forms MCP tools covering templates, lifecycle management, privacy-safe response analytics, invitations, and record mappings.
---

# Forms MCP Workflow

1. **Administrators:**
   - Start with `module://forms/overview` or `forms-catalog-tool` (`list_forms`, `get_form`, `list_templates`).
   - Use `forms-manage-lifecycle-tool` with `preview_publish` / `preview_close` before `publish` / `close` (`confirm: true`).
   - Use `forms-responses-analytics-tool` (`summarize` first, then `list_responses`); anonymous respondent identities are omitted and `is_sensitive` fields are masked automatically.
   - Use `forms-workflow-actions-tool` with `preview_invitations` / `preview_mapping` before queuing invitations or modifying linked student records (`confirm: true`).
2. **Students:** Use `forms-my-invitations-tool` to view strictly their own pending or completed invitations inside their active school.
3. **Privacy:** Never request or fabricate invitation tokens or anonymous respondent identities.
