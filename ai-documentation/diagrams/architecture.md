# System architecture diagrams

Logical runtime topology; a line describes an application interaction, not unrestricted network reachability. Compose networks and provider-specific egress remain explicit. Sources: [routing](../../app/bootstrap/app.php), [application Compose](../../docker/compose.yaml), [AI runtime](../../docker/ai-runtime.compose.yaml), [infrastructure](../../../../infrastructure/).

```mermaid
flowchart TB
  Browser[Dashboard browser] --> Gateway[Cloud gateway]
  API[Private API client] --> Gateway
  Visitor[Website visitor widget] --> Gateway
  Gateway --> Web[Nginx static assets and FastCGI]
  Web --> PHP[Laravel PHP application]
  PHP --> SQL[(MariaDB authoritative records)]
  PHP --> Redis[(Redis sessions cache queues locks)]
  PHP --> Ollama[Private Ollama inference]
  PHP --> Qdrant[(Private Qdrant derived vectors)]
  PHP --> Storage[(Private shared storage)]
  Redis --> Worker[Queue worker]
  Worker --> SQL
  Worker --> Storage
  Worker --> Ollama
  Worker --> Qdrant
  Worker --> Public[Allowed public website HTTPS]
  Worker --> Mail[Configured mail transport]
  Scheduler[Scheduler process] --> SQL
  Scheduler --> Redis
```

## Trust boundaries

```mermaid
flowchart LR
  subgraph External[Untrusted input]
    Client[Browser or API request]
    Site[Crawled public website]
    Model[Model output]
  end
  subgraph Application[Server-controlled checks]
    Auth[Identity and exact action authorization]
    Fetch[Pinned public fetch and crawl policy]
    Ground[SQL evidence and grounding validation]
    Commit[Current access recheck and settlement]
  end
  Client --> Auth
  Site --> Fetch
  Auth --> Ground
  Fetch --> Ground
  Model --> Ground
  Ground --> Commit
  Commit --> Response[Authorized response]
```
