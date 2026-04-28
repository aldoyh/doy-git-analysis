# Product Requirements Document (PRD)

## Doy Tasker

**Version:** 1.1.16  
**Status:** Active Development  
**Last Updated:** April 2026  
**Document Owner:** aldoyh  

---

## 1. Executive Summary

### 1.1 Product Overview

| Attribute | Description |
|----------|------------|
| **Product Name** | Doy Tasker |
| **Product Type** | Visual Studio Code Extension |
| **Category** | AI-Powered Productivity / Developer Tooling |
| **Core Summary** | AI-powered daily task management extension that tracks VS Code & GitHub activity, generates intelligent curated task lists via Ollama, and surfaces real project insights including repository duration tracking. |
| **Target Users** | Software developers who want AI-assisted task prioritization grounded in their actual development activity |

### 1.2 Problem Statement

Developers often work on multiple repositories and features simultaneously, but lack a unified view of their activity across:
- Code edits in VS Code
- GitHub events (PRs, issues, pushes, reviews)
- Time spent per repository

Without this unified context, developers struggle to:
- Prioritize next actions effectively
- Understand how long they've been working on specific projects
- Generate meaningful task lists from their actual workflow

### 1.3 Solution

Doy Tasker provides:
1. **Automatic activity tracking** — Records file edits and computes daily statistics
2. **GitHub integration** — Fetches events via OAuth (no tokens needed)
3. **AI-powered task generation** — Uses local Ollama models to generate prioritized tasks
4. **Repository duration tracking** — Shows how long since first/last commit
5. **Orchestration engine** — AI-generated execution plans for tasks

---

## 2. Product Architecture

### 2.1 High-Level Architecture

```
┌──────────────────────────────────────────────────────────────────────────────┐
│                     VS Code Host Environment                       │
├──────────────────────────────────────────────────────────────────────────────┤
│  ┌─────────────────────────────────────────────────────────────┐ │
│  │              Doy Tasker Extension (Node.js)               │ │
│  ├─────────────────────────────────────────────────────────────┤ │
│  │                                                         │ │
│  │  ┌─────────────┐  ┌─────────────┐  ┌────────────────┐   │ │
│  │  │Dashboard   │  │TaskProvider│  │Orchestration  │   │ │
│  │  │View       │  │          │  │View         │   │ │
│  │  └─────────────┘  └─────────────┘  └────────────────┘   │ │
│  │        │              │                │                   │ │
│  │        └──────────────┼────────────────┘                   │ │
│  │                       ▼                                  │ │
│  │  ┌─────────────────────────────────────────────┐         │ │
│  │  │         ActivityTracker                    │         │ │
│  │  │  • onDidChangeTextDocument             │         │ │
│  │  │  • onDidChangeActiveTextEditor      │         │ │
│  │  └─────────────────────────────────────────────┘         │ │
│  │                                                         │ │
│  └─────────────────────────────────────────────────────────────┘ │
│                              │                                │
│         ┌────────────────────�┼────────────────────┐         │
│         ▼                    ▼                    ▼         │
│  ┌────────────┐    ┌────────────┐    ┌─────────────┐      │
│  │Ollama     │    │GitHub API │    │Local Cache  │      │
│  │(LLM)      │    │(Events)  │    │(Workspace) │      │
│  └────────────┘    └────────────┘    └─────────────┘      │
└──────────────────────────────────────────────────────────────┘
```

### 2.2 Module Design

#### Module: `extension.js` (Entry Point)
- **Responsibility:** Extension lifecycle, command registration, service orchestration
- **Public API:**
  - `activate(context)` — Extension entry point
  - `deactivate()` — Cleanup on unload
  - `ensureServices(context)` — Lazy initialization of all services

#### Module: `activityTracker.js`
- **Responsibility:** Track VS Code file edits and compute daily statistics
- **Public API:**
  - `startTracking()` — Register event listeners
  - `stopTracking()` — Unregister listeners
  - `getDailyStats()` — Return `{ totalEdits, topFiles[], totalTime, date }`
  - `saveDailyStats()` — Persist to workspace state
  - `loadDailyStats()` — Hydrate from workspace state

- **Tracked Events:**
  - `onDidChangeTextDocument` — File edits
  - `onDidChangeActiveTextEditor` — File switches (for time tracking)
  - `onDidOpenTextDocument` — File opens

#### Module: `githubClient.js`
- **Responsibility:** GitHub API integration via VS Code OAuth
- **Public API:**
  - `authenticate(createIfNone)` — Request OAuth session
  - `restoreSession()` — Restore existing session without prompt
  - `isAuthenticated()` — Check auth status
  - `getUsername()` — Fetch authenticated user
  - `getRecentActivity(username, hours, eventTypes)` — Fetch filtered events
  - `getAccountRepositories()` — Fetch user's repos
  - `getRepositoryCommitSpan(repo)` — Get first/last commit dates
  - `logout()` — Clear session

- **API Endpoints Used:**
  - `GET /user` — User info
  - `GET /users/{user}/events` — Event stream
  - `GET /user/repos` — User repositories
  - `GET /repos/{owner}/{repo}/commits` — Repository commits

#### Module: `ollamaClient.js`
- **Responsibility:** Local LLM integration for task generation
- **Public API:**
  - `checkConnection()` — Test endpoint availability
  - `listModels()` — List available models
  - `generate(prompt, systemPrompt)` — Generate text
  - `generateTasks(vsCodeStats, githubStats, context)` — Generate task list
  - `refineTask(task, feedback)` — Refine task with feedback
  - `testModel(modelName)` — Health check single model
  - `healthCheckModels(modelNames)` — Health check all models in parallel
  - `filterHealthyModels()` — Filter to responsive models only

- **Communication:** HTTP to local Ollama (`http://localhost:11434`)

#### Module: `dashboardView.js`
- **Responsibility:** Main webview dashboard UI
- **Public API:**
  - `show()` — Open/create dashboard panel
  - `refresh()` — Full data refresh
  - `persistCache()` / `hydrateFromCache()` — State management
  - `generateReport()` — Generate text report panel
  - `setModel(model)` — Switch Ollama model
  - `refreshAvailableModels()` — Reload model list

- **UI Components:**
  - Header (logo, model selector, refresh, compact toggle)
  - Status bar (LLM status, Ollama connection, Tracking active, GitHub auth)
  - Stats cards (Edits Today, GitHub Events)
  - Project Essence section
  - AI Suggested Tasks list
  - Top Files list
  - GitHub Activity list
  - Project dropdown with commit durations

#### Module: `taskProvider.js`
- **Responsibility:** Sidebar tree view data provider
- **Public API:**
  - `refresh()` — Refresh tasks and report
  - `persistCache()` / `hydrateFromCache()` — State management
  - `editTask(taskItem)` — Edit via input box
  - `refineTask(taskItem)` — Refine via AI
  - `getTreeItem(element)` — Tree item factory
  - `getChildrenByView(viewId)` — Route to view-specific data

- **Tree Views:**
  - `doy-tasker-main` — Dashboard, Refresh, GitHub status
  - `doy-tasker-tasks` — Task list
  - `doy-tasker-report` — Report, stats

#### Module: `orchestrationView.js`
- **Responsibility:** AI-powered task execution planning
- **Public API:**
  - `show()` — Open orchestration panel
  - `addToOrchestration(task, index)` — Generate and add execution plan
  - `generateOrchestrationSteps(task)` — AI step generation
  - `executeStep(orchIndex, stepIndex)` — Execute single step
  - `executeAll(orchIndex)` — Execute all steps sequentially
  - `openProject(repoName)` — Open repo in new window
  - `clearHistory()` — Clear orchestration history

- **Step Types:**
  - `shell` — Terminal commands
  - `vscode` — VS Code actions (open project)
  - `manual` — Human actions

#### Module: `authCompat.js`
- **Responsibility:** VS Code authentication API compatibility shim
- **Handles:** API differences between VS Code versions

---

## 3. Functional Requirements

### 3.1 Activity Tracking

| ID | Requirement | Priority |
|----|-------------|----------|
| F1.1 | Record every file edit in VS Code with cumulative count | Must |
| F1.2 | Track active file time (switch → switch duration) | Must |
| F1.3 | Compute daily statistics: total edits, top files by frequency | Must |
| F1.4 | Persist across VS Code sessions | Must |
| F1.5 | Auto-reset stats on new day | Should |

### 3.2 GitHub Integration

| ID | Requirement | Priority |
|----|-------------|----------|
| F2.1 | OAuth authentication via VS Code's built-in provider | Must |
| F2.2 | Fetch recent events (pushes, PRs, reviews, issues, releases) | Must |
| F2.3 | Configurable event types filter | Should |
| F2.4 | Fetch user repositories (up to 500) | Should |
| F2.5 | Compute repository duration (first to last commit) | Should |
| F2.6 | Cache events for offline access | Should |

### 3.3 AI Task Generation

| ID | Requirement | Priority |
|----|-------------|----------|
| F3.1 | Connect to local Ollama instance | Must |
| F3.2 | List available Ollama models | Must |
| F3.3 | Test model health before use | Must |
| F3.4 | Generate prioritized task list from activity context | Must |
| F3.5 | Include evidence signals per task | Should |
| F3.6 | Add/edit/refine/delete tasks | Should |
| F3.7 | Fallback to rule-based tasks when Ollama unreachable | Must |

### 3.4 Dashboard UI

| ID | Requirement | Priority |
|----|-------------|----------|
| F4.1 | Display in webview panel | Must |
| F4.2 | Dark theme matching VS Code | Must |
| F4.3 | Model selector dropdown | Should |
| F4.4 | Compact / expanded density toggle | Should |
| F4.5 | Header parallax effect on mouse move | Nice |
| F4.6 | Repository duration display | Should |

### 3.5 Report Generation

| ID | Requirement | Priority |
|----|-------------|----------|
| F5.1 | Generate text report with stats and tasks | Should |
| F5.2 | Display in separate webview panel | Should |
| F5.3 | Export planning prompts | Nice |

### 3.6 Orchestration

| ID | Requirement | Priority |
|----|-------------|----------|
| F6.1 | Generate step-by-step execution plan from task | Should |
| F6.2 | Execute shell commands | Should |
| F6.3 | Execute VS Code actions (open project) | Nice |
| F6.4 | Track execution progress | Should |
| F6.5 | Persist orchestration history | Should |

### 3.7 Settings

| ID | Requirement | Priority |
|----|-------------|----------|
| F7.1 | Ollama endpoint configuration | Must |
| F7.2 | Model selection | Must |
| F7.3 | GitHub username override | Should |
| F7.4 | Activity window (hours) | Should |
| F7.5 | Event types filter | Should |
| F7.6 | Performance logging toggle | Nice |

---

## 4. Non-Functional Requirements

### 4.1 Performance

| Attribute | Requirement |
|-----------|-------------|
| Startup time | < 2 seconds to interactive |
| Activity tracking overhead | < 1ms per edit event |
| Model health check | < 8 seconds per model (parallel) |
| Task generation | < 60 seconds |

### 4.2 Reliability

| Attribute | Requirement |
|-----------|-------------|
| Offline mode | Graceful fallback to cached data |
| Memory cleanup | Dispose all listeners on deactivate |
| Stale cache | Hydrate before async refresh |

### 4.3 Security

| Attribute | Requirement |
|-----------|-------------|
| XSS | Escape all dynamic HTML values |
| API auth | Bearer token scheme |
| Credentials | No storage of PAT (use OAuth) |

### 4.4 Compatibility

| Attribute | Requirement |
|-----------|-------------|
| VS Code | >= 1.92.0 |
| Node.js | >= 20 (dev) |
| Ollama | Any version with `/api/generate` and `/api/tags` |

---

## 5. User Experience

### 5.1 User Flows

#### Flow: First-Time Setup
```
1. User installs extension from Marketplace
2. Extension activates → Shows status bar icon "Tasker"
3. User clicks icon → Opens dashboard (webview)
4. Dashboard shows:
   - "Ollama Disconnected" (yellow dot)
   - "GitHub Not Connected" (yellow dot)
5. User clicks "Connect GitHub" → OAuth popup
6. User authorizes → GitHub connected (green dot)
7. User starts Ollama → Ollama connected (green dot)
8. User clicks Refresh → Tasks generated
```

#### Flow: Daily Usage
```
1. User opens VS Code → Activity tracking starts
2. User works on code → Edits tracked
3. User clicks Tasker icon → Dashboard shows daily stats
4. User reviews AI-suggested tasks
5. User clicks task "Done" → Task marked complete
6. User clicks "Magic Wand" → Orchestration panel opens
7. User executes steps → Progress tracked
```

### 5.2 UI/UX Specifications

#### Color Palette
| Role | Color | Hex |
|------|-------|-----|
| Primary | Cyan | #64ffda |
| Background | Dark | #0d1117 |
| Surface | Darker | #161b22 |
| Surface Alt | Dark | #21262d |
| Text Primary | Light Gray | #c9d1d9 |
| Text Secondary | Gray | #8b949e |
| Accent Green | Green | #3fb950 |
| Accent Red | Red | #f85149 |
| Accent Yellow | Yellow | #d29922 |

#### Status Indicators
| State | Color | Dot |
|-------|-------|-----|
| Connected/Healthy | Green | 🟢 |
| Warning/Unreachable | Yellow | 🟡 |
| Error/Disconnected | Red | 🔴 |

#### Typography
| Element | Font | Size |
|---------|------|------|
| Headings | System | 1.0–1.8rem |
| Body | System | 0.9rem |
| Meta | System | 0.75–0.85rem |
| Code | Monospace | 0.85em |

#### Spacing
| Density | Padding | Margin |
|---------|---------|--------|
| Expanded | 1–1.5rem | 1.5rem |
| Compact | 0.55–0.9rem | 0.35–0.95rem |

### 5.3 Accessibility

| Feature | Implementation |
|---------|--------------|
| Reduced motion | `prefers-reduced-motion` respected for parallax |
| Keyboard | All actions via command palette |
| Screen readers | Semantic HTML markup |

---

## 6. Data Models

### 6.1 ActivityStats
```javascript
{
  date: string,           // "Mon Apr 28 2026"
  files: {               // { "/path/to/file.js": 5, ... }
    [filePath: string]: number
  },
  totalTime: number,      // milliseconds spent in editor
  edits: number          // total edit count today
}
```

### 6.2 Task
```javascript
{
  label: string,        // "Fix authentication in auth.js"
  done: boolean,     // false
  priority: "High" | "Medium" | "Low",
  evidence: string[], // ["Touches hot file auth.js", "High edit volume"]
  score: number,    // 55
  meta: string     // "Context-based suggestion"
}
```

### 6.3 GitHubEvent
```javascript
{
  type: "PushEvent" | "PullRequestEvent" | ...,
  repo: "owner/repo-name",
  date: "2026-04-28T10:30:00Z",
  payload: object
}
```

### 6.4 RepositoryCommitSpan
```javascript
{
  repo: "owner/repo-name",
  firstCommitDate: "2024-01-15T08:00:00Z",
  lastCommitDate: "2026-04-28T12:00:00Z",
  totalCommits: number,
  durationDays: number,
  totalDurationLabel: "1y 4mo 12d / 3 commits (0.2/day)"
}
```

### 6.5 Orchestration
```javascript
{
  id: "1234567890",
  originalTask: Task,
  taskIndex: number,
  createdAt: "2026-04-28T10:00:00Z",
  status: "pending" | "executing" | "completed" | "failed",
  steps: [
    {
      type: "shell" | "vscode" | "manual",
      description: "Run tests",
      command: "npm test",
      status: "pending" | "executing" | "completed" | "failed",
      executedAt: "2026-04-28T10:01:00Z",
      output: "..."
    }
  ],
  completedSteps: [0],   // indices
  failedSteps: []
}
```

---

## 7. API Contracts

### 7.1 Dashboard ↔ Extension Messages

```javascript
// Webview → Extension
{ command: "refresh" }
{ command: "generateReport" }
{ command: "editTask", index: number, newLabel: string }
{ command: "refineTask", index: number, feedback: string }
{ command: "deleteTask", index: number }
{ command: "addTask", label: string }
{ command: "completeTask", index: number }
{ command: "setModel", model: string }
{ command: "refreshModels" }
{ command: "orchestrateTask", index: number }
```

### 7.2 Settings Keys

| Key | Type | Default |
|-----|------|--------|
| `doy-tasker.ollamaEndpoint` | string | `http://localhost:11434` |
| `doy-tasker.ollamaModel` | string | `llama3.2` |
| `doy-tasker.headerImage` | string | `header2.jpeg` |
| `doy-tasker.enablePerformanceLogging` | boolean | `false` |
| `doy-tasker.githubToken` | string | `""` (deprecated) |
| `doy-tasker.githubUsername` | string | `""` |
| `doy-tasker.reportInterval` | string | `"daily"` |
| `doy-tasker.githubActivityHours` | number | `168` |
| `doy-tasker.githubEventTypes` | string[] | `[PushEvent, PullRequestEvent, ...]` |

---

## 8. Dependencies

### 8.1 Runtime

| Package | Version | Purpose |
|---------|---------|---------|
| VS Code API | ^1.92.0 | Extension host |

### 8.2 Dev

| Package | Version | Purpose |
|---------|---------|---------|
| @types/vscode | ^1.92.0 | TypeScript definitions |
| @vscode/test-cli | ^0.0.9 | Testing |
| @vscode/vsce | ^3.7.1 | Packaging |
| eslint | ^8.57.1 | Linting |
| typescript | ^5.4.5 | Type safety |

---

## 9. File Structure

```
doy-tasker/
├── package.json           # Extension manifest
├── src/
│   ├── extension.js       # Entry point, commands
│   ├── dashboardView.js  # Webview dashboard (1800+ lines HTML)
│   ├── taskProvider.js  # Sidebar tree provider
│   ├── orchestrationView.js # Execution plans
│   ├── githubClient.js # GitHub REST client
│   ├── ollamaClient.js # Ollama HTTP client
│   ├── activityTracker.js # File edit tracking
│   └── authCompat.js  # Auth API shim
├── assets/
│   ├── icon.png
│   ├── activitybar-icon.svg
│   └── header2.jpeg
├── test/
│   └── extension.test.js
├── package-lock.json
├── pnpm-lock.yaml
├── README.md
├── CHANGELOG.md
├── LICENSE.md
└── doy-tasker-1.1.16.vsix  # Built package
```

---

## 10. Release History

| Version | Date | Highlights |
|---------|------|------------|
| 0.1.0 | Initial | First release |
| 1.0.x | 2024 | Activity tracking, GitHub OAuth, Ollama tasks |
| 1.1.x | 2025–2026 | Task enrichment, execution plans, model health, orchestration |
| 1.1.9 | 2026-04-06 | Repository duration feature |

---

## 11. Known Issues

| Issue | Workaround |
|------|------------|
| Ollama required for AI tasks | Use cached/fallback tasks when offline |
| GitHub OAuth unavailable in web/remote | Warning shown |
| Repository duration requires auth | Show cached values |
| Empty repositories excluded from duration | Silently skip |

---

## 12. Future Considerations

| Feature | Priority |
|---------|----------|
| Multi-model support (GPT-4, Claude) | Backlog |
| Team/integrations dashboard | Backlog |
| Time tracking reports | Backlog |
| Desktop notifications | Backlog |
| Mobile companion app | Icebox |

---

## Appendix: Key Implementation Details

### Ollama Prompt Engineering

The task generation prompt includes:
1. **Observed VS Code signals** — Total edits, top files by frequency
2. **Observed GitHub signals** — Event counts, repo activity, event breakdown
3. **Prioritization rubric** — Unblock first → Stabilize next → Validate
4. **Output constraints** — numbered list, priority tags, action verbs

### Model Health Checking

```
1. GET /api/tags → list all models
2. For each model, POST /api/generate with test prompt "ok"
3. Parallel execution for speed
4. Filter to responsive models only
5. Auto-switch if configured model unhealthy
```

### XSS Protection

All user content passed through `escapeHtml()`:
- `&` → `&amp;`
- `<` → `&lt;`
- `>` → `&gt;`
- `"` → `&quot;`
- `'` → `&#039;`

---

*Document Version: 1.0*  
*Generated: April 2026*