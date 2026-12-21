# iTechOrbit Cloud application

Laravel 13 / Fortify / Vue 3 / Inertia 3 / TypeScript application with organization governance, website-bound subscriptions, manual payment verification and the AI Assistant product.

Start with the [canonical developer documentation](../ai-documentation/README.md), [development and initialization](../ai-documentation/08-development-and-deployment.md) and [security boundaries](../ai-documentation/07-security-and-permissions.md). The [workspace runbook](../../../docs/manual-local-environment.md) covers shared infrastructure. Production qualification and deployment remain separate gates.

Essential initialization data and environment-appropriate bootstrap accounts are documented in the development guide. Never publish their credentials or reuse the existing website's secrets.

### AI chatbot database tables

Chatbot-specific tables use the `pro_ac_` prefix: `pro_ac_chatbots`,
`pro_ac_knowledge_sources`, `pro_ac_knowledge_revisions`, `pro_ac_knowledge_chunks`,
`pro_ac_website_syncs`, `pro_ac_chat_completions`, `pro_ac_widget_sessions`, and
`pro_ac_ai_inference_runs`. Shared organizations, websites, users, billing,
API keys, and usage tables retain their existing names.

Migration `2026_12_19_000001_prefix_chatbot_product_tables` atomically renames the
existing tables in MariaDB, preserving rows, indexes, and foreign keys. Historical
migrations retain the original names so fresh installations and existing databases
follow the same migration path. Stop application writes, workers, and the scheduler
while deploying this migration together with the updated application image; old
application code cannot use the renamed tables. Keep a database backup before
applying schema changes. Public routes and permission names keep their existing names.
