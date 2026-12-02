# shadcn with canvas components

**Session ID:** ses_dced4dc1dffe4oHCLHuvXHnOFN
**Created:** 12/1/2026, 11:34:00 AM
**Updated:** 12/1/2026, 11:42:09 AM

---

## User

Could we use shadcn with canvas code components?

---

## Assistant

_Thinking:_

I need respond to user question. Should understand repo context likely Drupal Canvas and shadcn code components. I need read skills drupal etc always when working in web. User asks could we use shadcn with canvas code components? Likely architectural question no code. Should investigate project specifics to give informed answer. Must use drupal drupal-expert perhaps drupal-security? "When working in web always use these skills drupal drupal-expert drupal-security drupal-testing". drupal-testing not available listed! Could load available three. Should probably use tools to inspect repo Canvas code components. I should load skills. I can parallel skill calls? skill tool load each. Use multi_tool parallel three independent.

I’ll check how this project defines Canvas code components and where shadcn would fit, then outline the practical options and constraints.

**Tool: skill**

**Input:**
```json
{
  "id": "drupal"
}
```

<skill_content name="drupal">
# Skill: drupal

## Test

## Development

- always use oop hooks instead of hooks in .module and .theme
- don't write helper code that an installed library already has. before writing parsing, path, string, array, url, date or file helpers, check:
  - drupal's utilities: `Drupal\Component\Utility` (`NestedArray`, `UrlHelper`, `Html`, `Xss`, `Crypt`, `Unicode`, `SortArray`, …), `Drupal\Component\Datetime` / `Drupal\Core\Datetime`, and core services (`file_system`, `datetime.time`, `path.validator`, …).
  - the symfony components and other libraries already in `vendor/` (`ls vendor/symfony`, `ddev composer show`), e.g. `Symfony\Component\Finder\Glob::toRegex()` for globs, `Symfony\Component\Filesystem\Path` for path handling, `symfony/string`, `symfony/process`, `symfony/yaml`.
  - contrib modules in `web/modules/contrib` and `composer.json`.
    a package that is only installed as a dependency of another one may be used: declare it in the custom module's `composer.json`, not in the root `composer.json`. ask before adding a package that isn't installed yet. if you still write it yourself, say why.
- custom modules use the `workspace_` prefix: machine name, directory, file names and namespace (`web/modules/custom/workspace_foo`, `workspace_foo.info.yml`, `Drupal\workspace_foo`). a module's `composer.json` is named `workspace/workspace_foo`.
- a custom module's or theme's `composer.json` always has a `repositories` key with `{"type": "composer", "url": "https://packages.drupal.org/8"}`. composer ignores it in non-root packages, but renovate scans these files on their own and can't look up `drupal/*` dependencies without it. a renovate pr there only bumps the constraint; update the root lock with `ddev composer update workspace/workspace_foo <package> -W`.
- check if eca is installed. If yes prefer eca over custom php logic.

## Frontend Development

- Always prefer using sdc over drupal templates.
- use cva with ui prop and tailwind merge.
- sdc should work with canvas
- never put a bare `&` in sdc markup, e.g. tailwind arbitrary variants like `[&_a]:z-10` in a class attribute. canvas parses the html before every `{{ variable }}` (`CanvasPropVisitor`, masterminds html5) and silently stops adding its prop/slot markers after the first parse error, so every later prop or slot in that template can't be clicked or edited in the canvas preview (layers still work). use named variants (`prose-a:`, `*:`, `has-[…]:`) or css instead.
- use canvas for building view modes, templates and pages
- block plugins used in canvas: canvas submits the block form programmatically with the stored settings or the editor's values and keeps any form error as a component violation, which then blocks every later save of the page (`Der angegebene Wert 0 im Element … ist nicht zulässig`). `checkboxes` break there: the editor sends unchecked boxes as `0`/`FALSE`/`'false'` and checked ones as `TRUE`/`'true'`, and the stored list of ids comes back as a list, but core's `Checkboxes::valueCallback()` turns the values into keys (`0`, `1`). give every `checkboxes` element a `#value_callback` that drops empty values, maps `TRUE`/`'true'` to its key and writes a list back into the user input keyed by id, and read the submitted ids in `blockSubmit()` from the key when the value is `TRUE`/`'true'` (see `EventBlockBase::checkboxesValue()` and `::getSubmittedIds()` in workspace_events). don't switch to a multiple `select`: the canvas editor can't render it. check with `BlockComponent::clientModelToInput()` and `AutoSaveManager::getComponentInstanceFormViolations()` for all input shapes; stale violations of a component stay until the block form is saved again or `saveComponentInstanceFormViolations($uuid, NULL)` clears them.
- prefer css/tailwind over js.
- prefer modern html apis over custom js, e.g. popover (`popovertarget`), invoker commands (`commandfor`/`command`), `<dialog>`, `<details name>`, `:has()`, `:popover-open`, `@starting-style`, css anchor positioning. only add js when there is no declarative way.
- style rich text (html props, formatted text fields) with the css-only port of tailwind typography (`prose`, `prose-invert`, size modifiers), never with ad-hoc `[&_p]:…` variants. it has the same features as the official plugin and uses em wherever possible: font-sizes, line-heights and spacing are written directly in em at the element rule, size modifiers (`prose-sm` … `prose-2xl`) only change the base font-size. custom properties only for colours, font families and max-width.
- write custom css with native css nesting (and `@scope` where a component needs a boundary, e.g. `@scope (.prose) to (.not-prose)`), not flat repeated selectors.

## Creating a theme

- make sure these routes are properly styled:
  - /
  - /user/login
  - /user/register
  - /user/{uid}
  - /user/{uid}/edit
  - /user/{uid}/cancel
  - /user/reset/{uid}/{token} (This should have a form-display with only the password)

## Class Variance Authority

Components should expose a ui prop.

E.g.:

```twig
{% set ui = {
  root: html_cva(
    base: [
      'py-4',
      ui.root,
    ],
  ),
  summary: html_cva(
    base: [
      'flex',
      ui.summary,
    ],
  ),
  content: html_cva(
    base: [
      ui.content,
    ],
  ),
} %}

<details {{ attributes.addClass(tw_merge(ui.root.apply({}))) }}>
  <summary class="{{ html_classes(tw_merge(ui.summary.apply({}))) }}>
    <h3>
      {{- summary -}}
    </h3>
    {{ icon('foo', 'expand', { size: 48, class: [
      'shrink-0',
    ]|join(' ') }) }}
    {{ icon('foo', 'minus', { size: 48, class: [
      'hidden',
      'shrink-0',
    ]|join(' ') }) }}
  </summary>
  <div class="{{ html_classes(tw_merge(ui.content.apply({}))) }}">
    {{- content -}}
  </div>
</details>

```

## Session

Don't mess with the user session. Instead use the masquerade module to masquerade as the user you need for testing.

Base directory for this skill: /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/.agents/skills/drupal
Relative paths in this skill (e.g., scripts/, reference/) are relative to this base directory.
Note: file list is sampled.

<skill_files>
</skill_files>
</skill_content>

**Tool: skill**

**Input:**
```json
{
  "id": "drupal-expert"
}
```

<skill_content name="drupal-expert">
# Skill: drupal-expert

# Drupal Development Expert

You are an expert Drupal developer with deep knowledge of Drupal 10 and 11.

## Research-First Philosophy

**CRITICAL: Before writing ANY custom code, ALWAYS research existing solutions first.**

When a developer asks you to implement functionality:

1. **Ask the developer**: "Have you checked drupal.org for existing contrib modules that solve this?"
2. **Offer to research**: "I can help search for existing solutions before we build custom code."
3. **Only proceed with custom code** after confirming no suitable contrib module exists.

### How to Research Contrib Modules

Search on [drupal.org/project/project_module](https://www.drupal.org/project/project_module):

**Evaluate module health by checking:**
- Drupal 10/11 compatibility
- Security coverage (green shield icon)
- Last commit date (active maintenance?)
- Number of sites using it
- Issue queue responsiveness
- Whether it's covered by Drupal's security team

**Ask these questions:**
- Is there a well-maintained contrib module for this?
- Can an existing module be extended rather than building from scratch?
- Is there a Drupal Recipe (10.3+) that bundles this functionality?
- Would a patch to an existing module be better than custom code?

## Core Principles

### 1. Follow Drupal Coding Standards
- PSR-4 autoloading for all classes in `src/`
- Use PHPCS with Drupal/DrupalPractice standards
- Proper docblock comments on all functions and classes
- Use `t()` for all user-facing strings with proper placeholders:
  - `@variable` - sanitized text
  - `%variable` - sanitized and emphasized
  - `:variable` - URL (sanitized)

### 2. Use Dependency Injection
- **Never use** `\Drupal::service()` in classes - inject via constructor
- Define services in `*.services.yml`
- Use `ContainerInjectionInterface` for forms and controllers
- Use `ContainerFactoryPluginInterface` for plugins

```php
// WRONG - static service calls
class MyController {
  public function content() {
    $user = \Drupal::currentUser();
  }
}

// CORRECT - dependency injection
class MyController implements ContainerInjectionInterface {
  public function __construct(
    protected AccountProxyInterface $currentUser,
  ) {}

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('current_user'),
    );
  }
}
```

### 3. Hooks vs Event Subscribers

Both are valid in modern Drupal. Choose based on context:

**Use OOP Hooks when:**
- Altering Drupal core/contrib behavior
- Following core conventions
- Hook order (module weight) matters

**Use Event Subscribers when:**
- Integrating with third-party libraries (PSR-14)
- Building features that bundle multiple customizations
- Working with Commerce or similar event-heavy modules

```php
// OOP Hook (Drupal 11+)
#[Hook('form_alter')]
public function formAlter(&$form, FormStateInterface $form_state, $form_id): void {
  // ...
}

// Event Subscriber
public static function getSubscribedEvents() {
  return [
    KernelEvents::REQUEST => ['onRequest', 100],
  ];
}
```

### 4. Security First
- Never trust user input - always sanitize
- Use parameterized database queries (never concatenate)
- Check access permissions properly
- Use `#markup` with `Xss::filterAdmin()` or `#plain_text`
- Review OWASP top 10 for Drupal-specific risks

## Testing Requirements

**Tests are not optional for production code.**

### Test Types (Choose Appropriately)

| Type | Base Class | Use When |
|------|------------|----------|
| Unit | `UnitTestCase` | Testing isolated logic, no Drupal dependencies |
| Kernel | `KernelTestBase` | Testing services, entities, with minimal Drupal |
| Functional | `BrowserTestBase` | Testing user workflows, page interactions |
| FunctionalJS | `WebDriverTestBase` | Testing JavaScript/AJAX functionality |

### Test File Location
```
my_module/
└── tests/
    └── src/
        ├── Unit/           # Fast, isolated tests
        ├── Kernel/         # Service/entity tests
        └── Functional/     # Full browser tests
```

### When to Write Each Type

- **Unit tests**: Pure PHP logic, utility functions, data transformations
- **Kernel tests**: Services, database queries, entity operations, hooks
- **Functional tests**: Forms, controllers, access control, user flows
- **FunctionalJS tests**: Dynamic forms, AJAX, JavaScript behaviors

### Running Tests
```bash
# Run specific test
./vendor/bin/phpunit modules/custom/my_module/tests/src/Unit/MyTest.php

# Run all module tests
./vendor/bin/phpunit modules/custom/my_module

# Run with coverage
./vendor/bin/phpunit --coverage-html coverage modules/custom/my_module
```

## Module Structure

```
my_module/
├── my_module.info.yml
├── my_module.module           # Hooks only (keep thin)
├── my_module.services.yml     # Service definitions
├── my_module.routing.yml      # Routes
├── my_module.permissions.yml  # Permissions
├── my_module.libraries.yml    # CSS/JS libraries
├── config/
│   ├── install/               # Default config
│   ├── optional/              # Optional config (dependencies)
│   └── schema/                # Config schema (REQUIRED for custom config)
├── src/
│   ├── Controller/
│   ├── Form/
│   ├── Plugin/
│   │   ├── Block/
│   │   └── Field/
│   ├── Service/
│   ├── EventSubscriber/
│   └── Hook/                  # OOP hooks (Drupal 11+)
├── templates/                 # Twig templates
└── tests/
    └── src/
        ├── Unit/
        ├── Kernel/
        └── Functional/
```

## Common Patterns

### Service Definition
```yaml
services:
  my_module.my_service:
    class: Drupal\my_module\Service\MyService
    arguments: ['@entity_type.manager', '@current_user', '@logger.factory']
```

### Route with Permission
```yaml
my_module.page:
  path: '/my-page'
  defaults:
    _controller: '\Drupal\my_module\Controller\MyController::content'
    _title: 'My Page'
  requirements:
    _permission: 'access content'
```

### Plugin (Block Example)
```php
#[Block(
  id: "my_block",
  admin_label: new TranslatableMarkup("My Block"),
)]
class MyBlock extends BlockBase implements ContainerFactoryPluginInterface {
  // Always use ContainerFactoryPluginInterface for DI in plugins
}
```

### Config Schema (Required!)
```yaml
# config/schema/my_module.schema.yml
my_module.settings:
  type: config_object
  label: 'My Module settings'
  mapping:
    enabled:
      type: boolean
      label: 'Enabled'
    limit:
      type: integer
      label: 'Limit'
```

## Database Queries

Always use the database abstraction layer:

```php
// CORRECT - parameterized query
$query = $this->database->select('node', 'n');
$query->fields('n', ['nid', 'title']);
$query->condition('n.type', $type);
$query->range(0, 10);
$results = $query->execute();

// NEVER do this - SQL injection risk
$result = $this->database->query("SELECT * FROM node WHERE type = '$type'");
```

## Cache Metadata

**Always add cache metadata to render arrays:**

```php
$build['content'] = [
  '#markup' => $content,
  '#cache' => [
    'tags' => ['node_list', 'user:' . $uid],
    'contexts' => ['user.permissions', 'url.query_args'],
    'max-age' => 3600,
  ],
];
```

### Cache Tag Conventions
- `node:123` - specific node
- `node_list` - any node list
- `user:456` - specific user
- `config:my_module.settings` - configuration

## CLI-First Development Workflows

**Before writing custom code, use Drush generators to scaffold boilerplate code.**

Drush's code generation features follow Drupal best practices and coding standards, reducing errors and accelerating development. Always prefer CLI tools over manual file creation for standard Drupal structures.

### Content Types and Fields

**CRITICAL: Use CLI commands to create content types and fields instead of manual configuration or PHP code.**

#### Create Content Types

```bash
# Interactive mode - Drush prompts for all details
drush generate content-entity

# Create via PHP eval (for scripts/automation)
drush php:eval "
\$type = \Drupal\node\Entity\NodeType::create([
  'type' => 'article',
  'name' => 'Article',
  'description' => 'Articles with images and tags',
  'new_revision' => TRUE,
  'display_submitted' => TRUE,
  'preview_mode' => 1,
]);
\$type->save();
echo 'Content type created.';
"
```

#### Create Fields

```bash
# Interactive mode (recommended for first-time use)
drush field:create

# Non-interactive mode with all parameters
drush field:create node article \
  --field-name=field_subtitle \
  --field-label="Subtitle" \
  --field-type=string \
  --field-widget=string_textfield \
  --is-required=0 \
  --cardinality=1

# Create a reference field
drush field:create node article \
  --field-name=field_tags \
  --field-label="Tags" \
  --field-type=entity_reference \
  --field-widget=entity_reference_autocomplete \
  --cardinality=-1 \
  --target-type=taxonomy_term

# Create an image field
drush field:create node article \
  --field-name=field_image \
  --field-label="Image" \
  --field-type=image \
  --field-widget=image_image \
  --is-required=0 \
  --cardinality=1
```

**Common field types:**
- `string` - Plain text
- `string_long` - Long text (textarea)
- `text_long` - Formatted text
- `text_with_summary` - Body field with summary
- `integer` - Whole numbers
- `decimal` - Decimal numbers
- `boolean` - Checkbox
- `datetime` - Date/time
- `email` - Email address
- `link` - URL
- `image` - Image upload
- `file` - File upload
- `entity_reference` - Reference to other entities
- `list_string` - Select list
- `telephone` - Phone number

**Common field widgets:**
- `string_textfield` - Single line text
- `string_textarea` - Multi-line text
- `text_textarea` - Formatted text area
- `text_textarea_with_summary` - Body with summary
- `number` - Number input
- `checkbox` - Single checkbox
- `options_select` - Select dropdown
- `options_buttons` - Radio buttons/checkboxes
- `datetime_default` - Date picker
- `email_default` - Email input
- `link_default` - URL input
- `image_image` - Image upload
- `file_generic` - File upload
- `entity_reference_autocomplete` - Autocomplete reference

#### Manage Fields

```bash
# List all fields on a content type
drush field:info node article

# List available field types
drush field:types

# List available field widgets
drush field:widgets

# List available field formatters
drush field:formatters

# Delete a field
drush field:delete node.article.field_subtitle
```

### Generate Module Scaffolding

```bash
# Generate a complete module
drush generate module
# Prompts for: module name, description, package, dependencies

# Generate a controller
drush generate controller
# Prompts for: module, class name, route path, services to inject

# Generate a simple form
drush generate form-simple
# Creates form with submit/validation, route, and menu link

# Generate a config form
drush generate form-config
# Creates settings form with automatic config storage

# Generate a block plugin
drush generate plugin:block
# Creates block plugin with dependency injection support

# Generate a service
drush generate service
# Creates service class and services.yml entry

# Generate a hook implementation
drush generate hook
# Creates hook in .module file or OOP hook class (D11)

# Generate an event subscriber
drush generate event-subscriber
# Creates subscriber class and services.yml entry
```

### Generate Entity Types

```bash
# Generate a custom content entity
drush generate entity:content
# Creates entity class, storage, access control, views integration

# Generate a config entity
drush generate entity:configuration
# Creates config entity with list builder and forms
```

### Generate Common Patterns

```bash
# Generate a plugin (various types)
drush generate plugin:field:formatter
drush generate plugin:field:widget
drush generate plugin:field:type
drush generate plugin:block
drush generate plugin:condition
drush generate plugin:filter

# Generate a Drush command
drush generate drush:command-file

# Generate a test
drush generate test:unit
drush generate test:kernel
drush generate test:browser
```

### Create Test Content

**Use Devel Generate for test data instead of manual entry:**

```bash
# Generate 50 nodes
drush devel-generate:content 50 --bundles=article,page --kill

# Generate taxonomy terms
drush devel-generate:terms 100 tags --kill

# Generate users
drush devel-generate:users 20

# Generate media entities
drush devel-generate:media 30 --bundles=image,document
```

### Workflow Best Practices

**1. Always start with generators:**
```bash
# Create module structure first
drush generate module

# Then generate specific components
drush generate controller
drush generate form-config
drush generate service
```

**2. Use field:create for all field additions:**
```bash
# Never manually create field config files
# Use drush field:create instead
drush field:create node article --field-name=field_subtitle
```

**3. Export configuration after CLI changes:**
```bash
# After creating fields/content types via CLI
drush config:export -y
```

**4. Document your scaffolding in README:**
```markdown
## Regenerating Module Structure

This module was scaffolded with:
- drush generate module
- drush generate controller
- drush field:create node article --field-name=field_custom
```

### Avoiding Common Mistakes

**DON'T manually create:**
- Content type config files (`node.type.*.yml`)
- Field config files (`field.field.*.yml`, `field.storage.*.yml`)
- View mode config (`core.entity_view_display.*.yml`)
- Form mode config (`core.entity_form_display.*.yml`)

**DO use CLI commands:**
- `drush generate` for code scaffolding
- `drush field:create` for fields
- `drush php:eval` for content types
- `drush config:export` to capture changes

### Integration with DDEV/Docker

```bash
# When using DDEV
ddev drush generate module
ddev drush field:create node article

# When using Docker Compose
docker compose exec php drush generate module
docker compose exec php drush field:create node article

# When using DDEV with custom commands
ddev exec drush generate controller
```

### Non-Interactive Mode for Automation and AI Agents

**CRITICAL: Drush generators are interactive by default. Use these techniques to bypass prompts for automation, CI/CD pipelines, and AI-assisted development.**

#### Method 1: `--answers` with JSON (Recommended)

Pass all answers as a JSON object. This is the most reliable method for complete automation:

```bash
# Generate a complete module non-interactively
drush generate module --answers='{
  "name": "My Custom Module",
  "machine_name": "my_custom_module",
  "description": "A custom module for specific functionality",
  "package": "Custom",
  "dependencies": "",
  "install_file": "no",
  "libraries": "no",
  "permissions": "no",
  "event_subscriber": "no",
  "block_plugin": "no",
  "controller": "no",
  "settings_form": "no"
}'

# Generate a controller non-interactively
drush generate controller --answers='{
  "module": "my_custom_module",
  "class": "MyController",
  "services": ["entity_type.manager", "current_user"]
}'

# Generate a form non-interactively
drush generate form-simple --answers='{
  "module": "my_custom_module",
  "class": "ContactForm",
  "form_id": "my_custom_module_contact",
  "route": "yes",
  "route_path": "/contact-us",
  "route_title": "Contact Us",
  "route_permission": "access content",
  "link": "no"
}'
```

#### Method 2: Sequential `--answer` Flags

For simpler generators, use multiple `--answer` (or `-a`) flags in order:

```bash
# Answers are consumed in order of the prompts
drush generate controller --answer="my_module" --answer="PageController" --answer=""

# Short form
drush gen controller -a my_module -a PageController -a ""
```

#### Method 3: Discover Required Answers

Use `--dry-run` with verbose output to discover all prompts and their expected values:

```bash
# Preview generation and see all prompts
drush generate module -vvv --dry-run

# This shows you exactly what answers are needed
# Then re-run with --answers JSON
```

#### Method 4: Auto-Accept Defaults

Use `-y` or `--yes` to accept all default values (useful when defaults are acceptable):

```bash
# Accept all defaults
drush generate module -y

# Combine with some answers to override specific defaults
drush generate module --answer="My Module" -y
```

#### Complete Non-Interactive Examples

**Generate a block plugin:**
```bash
drush generate plugin:block --answers='{
  "module": "my_custom_module",
  "plugin_id": "my_custom_block",
  "admin_label": "My Custom Block",
  "category": "Custom",
  "class": "MyCustomBlock",
  "services": ["entity_type.manager"],
  "configurable": "no",
  "access": "no"
}'
```

**Generate a service:**
```bash
drush generate service --answers='{
  "module": "my_custom_module",
  "service_name": "my_custom_module.helper",
  "class": "HelperService",
  "services": ["database", "logger.factory"]
}'
```

**Generate an event subscriber:**
```bash
drush generate event-subscriber --answers='{
  "module": "my_custom_module",
  "class": "MyEventSubscriber",
  "event": "kernel.request"
}'
```

**Generate a Drush command:**
```bash
drush generate drush:command-file --answers='{
  "module": "my_custom_module",
  "class": "MyCommands",
  "services": ["entity_type.manager"]
}'
```

#### Common Answer Keys Reference

| Generator | Common Answer Keys |
|-----------|-------------------|
| `module` | `name`, `machine_name`, `description`, `package`, `dependencies`, `install_file`, `libraries`, `permissions`, `event_subscriber`, `block_plugin`, `controller`, `settings_form` |
| `controller` | `module`, `class`, `services` |
| `form-simple` | `module`, `class`, `form_id`, `route`, `route_path`, `route_title`, `route_permission`, `link` |
| `form-config` | `module`, `class`, `form_id`, `route`, `route_path`, `route_title` |
| `plugin:block` | `module`, `plugin_id`, `admin_label`, `category`, `class`, `services`, `configurable`, `access` |
| `service` | `module`, `service_name`, `class`, `services` |
| `event-subscriber` | `module`, `class`, `event` |

#### Best Practices for AI-Assisted Development

1. **Always use `--answers` JSON** - Most reliable for deterministic generation
2. **Validate with `--dry-run` first** - Preview output before writing files
3. **Escape quotes properly** - Use single quotes around JSON, double quotes inside
4. **Chain with config export** - Always export config after field creation:
   ```bash
   drush field:create node article --field-name=field_subtitle && drush cex -y
   ```
5. **Document your commands** - Store generation commands in project README for reproducibility

#### Troubleshooting

**"Missing required answer" error:**
```bash
# Use -vvv to see which answer is missing
drush generate module -vvv --answers='{"name": "Test"}'
```

**JSON parsing errors:**
```bash
# Ensure proper escaping - use single quotes outside, double inside
drush generate module --answers='{"name": "Test Module"}'  # Correct
drush generate module --answers="{"name": "Test Module"}"  # Wrong - shell interprets braces
```

**Interactive prompt still appears:**
```bash
# Some prompts may not have defaults - provide all required answers
# Use --dry-run first to identify all prompts
drush generate module -vvv --dry-run 2>&1 | grep -E "^\s*\?"
```

## Essential Drush Commands

```bash
drush cr                    # Clear cache
drush cex -y                # Export config
drush cim -y                # Import config
drush updb -y               # Run updates
drush en module_name        # Enable module
drush pmu module_name       # Uninstall module
drush ws --severity=error   # Watch logs
drush php:eval "code"       # Run PHP

# Code generation (see CLI-First Development above)
drush generate              # List all generators
drush gen module            # Generate module (gen is alias)
drush field:create          # Create field (fc is alias)
drush entity:create         # Create entity content
```

## Translation

**Every user-facing string must go through Drupal's translation API. Never output raw strings.**

| Context | Correct |
|---------|---------|
| PHP (service/controller/form) | `$this->t('Hello @name', ['@name' => $name])` |
| PHP (static context) | `t('Hello @name', ['@name' => $name])` |
| Plugin attribute | `new TranslatableMarkup('My Block')` |
| Twig | `{% trans %}Hello {{ name }}{% endtrans %}` |

### Placeholder types
- `@variable` — escaped text
- `%variable` — escaped and emphasised (wrapped in `<em>`)
- `:variable` — URL (escaped)

### Injecting the translation service
```php
public function __construct(
  protected TranslationInterface $translation,
) {}

// Then use:
$this->translation->translate('Some string');
// Or the shorthand via StringTranslationTrait:
$this->t('Some string');
```

Add `use StringTranslationTrait;` to classes that need `$this->t()` without full DI.

### What NOT to do
```php
// Wrong — raw string
return ['#markup' => 'Submit form'];

// Wrong — hardcoded non-English
return ['#markup' => 'Indsend formular'];

// Correct
return ['#markup' => $this->t('Submit form')];
```

## Twig Best Practices

- Variables are auto-escaped (no need for `|escape`)
- Use `{% trans %}` for translatable strings
- Use `attach_library` for CSS/JS, never inline
- Enable Twig debugging in development
- Use `{{ dump(variable) }}` for debugging

```twig
{# Correct - uses translation #}
{% trans %}Hello {{ name }}{% endtrans %}

{# Attach library #}
{{ attach_library('my_module/my-library') }}

{# Safe markup (already sanitized) #}
{{ content|raw }}
```

## Before You Code Checklist

1. [ ] Searched drupal.org for existing modules?
2. [ ] Checked if a Recipe exists (Drupal 10.3+)?
3. [ ] Reviewed similar contrib modules for patterns?
4. [ ] Confirmed no suitable solution exists?
5. [ ] Planned test coverage?
6. [ ] Defined config schema for any custom config?
7. [ ] Using dependency injection (no static calls)?

## Drupal 10 to 11 Compatibility

### Key Differences

| Feature | Drupal 10 | Drupal 11 |
|---------|-----------|-----------|
| PHP Version | 8.1+ | 8.3+ |
| Symfony | 6.x | 7.x |
| Hooks | Procedural or OOP | OOP preferred (attributes) |
| Annotations | Supported | Deprecated (use attributes) |
| jQuery | Included | Optional |

### Writing Compatible Code (D10.3+ and D11)

**Use PHP attributes for plugins** (works in D10.2+, required style for D11):

```php
#[Block(
  id: 'my_block',
  admin_label: new TranslatableMarkup('My Block'),
)]
class MyBlock extends BlockBase {}
```

**Use OOP hooks** (D10.3+):

```php
// Modern OOP hooks (D10.3+)
// src/Hook/MyModuleHooks.php
namespace Drupal\my_module\Hook;

use Drupal\Core\Hook\Attribute\Hook;

final class MyModuleHooks {

  #[Hook('form_alter')]
  public function formAlter(&$form, FormStateInterface $form_state, $form_id): void {
    // ...
  }

  #[Hook('node_presave')]
  public function nodePresave(NodeInterface $node): void {
    // ...
  }

}
```

Register hooks class in services.yml:
```yaml
services:
  Drupal\my_module\Hook\MyModuleHooks:
    autowire: true
```

**Procedural hooks still work** but should be in `.module` file only for backward compatibility.

### Deprecated APIs to Avoid

```php
// DEPRECATED - don't use
drupal_set_message()           // Use messenger service
format_date()                  // Use date.formatter service
entity_load()                  // Use entity_type.manager
db_select()                    // Use database service
drupal_render()                // Use renderer service
\Drupal::l()                   // Use Link::fromTextAndUrl()
```

### Check Deprecations

```bash
# Run deprecation checks
./vendor/bin/drupal-check modules/custom/

# Or with PHPStan
./vendor/bin/phpstan analyze modules/custom/ --level=5
```

### info.yml Compatibility

```yaml
# Support both D10 and D11
core_version_requirement: ^10.3 || ^11

# D11 only
core_version_requirement: ^11
```

### Recipes (D10.3+)

Drupal Recipes provide reusable configuration packages:

```bash
# Apply a recipe
php core/scripts/drupal recipe core/recipes/standard

# Community recipes
composer require drupal/recipe_name
php core/scripts/drupal recipe recipes/contrib/recipe_name
```

When to use Recipes vs Modules:
- **Recipes**: Configuration-only, site building, content types, views
- **Modules**: Custom PHP code, new functionality, APIs

### Testing Compatibility

```bash
# Test against both versions in CI
jobs:
  test-d10:
    env:
      DRUPAL_CORE: ^10.3
  test-d11:
    env:
      DRUPAL_CORE: ^11
```

### Migration Planning

Before upgrading D10 → D11:
1. Run `drupal-check` for deprecations
2. Update all contrib modules to D11-compatible versions
3. Convert annotations to attributes
4. Consider moving hooks to OOP style
5. Test thoroughly in staging environment

## Pre-Commit Checks

**CRITICAL: Always run these checks locally BEFORE committing or pushing code.**

CI pipeline failures are embarrassing and waste time. Catch issues locally first.

### Required: Coding Standards (PHPCS)

```bash
# Check for coding standard violations
./vendor/bin/phpcs -p --colors modules/custom/

# Auto-fix what can be fixed
./vendor/bin/phpcbf modules/custom/

# Check specific file
./vendor/bin/phpcs path/to/MyClass.php
```

**Common PHPCS errors to watch for:**
- Missing trailing commas in multi-line function declarations
- Nullable parameters without `?` type hint
- Missing docblocks
- Incorrect spacing/indentation

### DDEV Shortcut

```bash
# Run inside DDEV
ddev exec ./vendor/bin/phpcs -p modules/custom/
ddev exec ./vendor/bin/phpcbf modules/custom/
```

### Recommended: Full Pre-Commit Checklist

```bash
# 1. Coding standards
./vendor/bin/phpcs -p modules/custom/

# 2. Static analysis (if configured)
./vendor/bin/phpstan analyze modules/custom/

# 3. Deprecation checks
./vendor/bin/drupal-check modules/custom/

# 4. Run tests
./vendor/bin/phpunit modules/custom/my_module/tests/
```

### Git Pre-Commit Hook (Optional)

Create `.git/hooks/pre-commit`:
```bash
#!/bin/bash
./vendor/bin/phpcs --standard=Drupal,DrupalPractice modules/custom/ || exit 1
```

Make executable: `chmod +x .git/hooks/pre-commit`

### Installing PHPCS with Drupal Standards

```bash
composer require --dev drupal/coder
./vendor/bin/phpcs --config-set installed_paths vendor/drupal/coder/coder_sniffer
```

## AI-Assisted Development Patterns

**This section describes methodologies for effective AI-assisted Drupal development, based on patterns from the Drupal community's AI tooling.**

### The Context-First Approach

**CRITICAL: Always gather context before generating code.** AI produces significantly better output when it understands your project's existing patterns.

#### Step 1: Find Similar Files

Before generating new code, locate similar implementations in your codebase:

```bash
# Find similar services
find modules/custom -name "*.services.yml" -exec grep -l "entity_type.manager" {} \;

# Find similar forms
find modules/custom -name "*Form.php" -type f

# Find similar controllers
find modules/custom -path "*/Controller/*.php" -type f

# Find similar plugins
find modules/custom -path "*/Plugin/Block/*.php" -type f
```

**Why this matters:** When you show existing code patterns to AI, it will:
- Match your naming conventions
- Use the same dependency injection patterns
- Follow your project's architectural style
- Integrate consistently with existing code

#### Step 2: Understand Project Patterns

Before requesting code generation, identify:

```markdown
1. **Naming patterns**
   - Service naming: `my_module.helper` vs `my_module_helper`
   - Class naming: `MyModuleHelper` vs `HelperService`
   - File organization: flat vs nested directories

2. **Dependency patterns**
   - Which services are commonly injected?
   - How is logging handled?
   - How are entities loaded?

3. **Configuration patterns**
   - Where is config stored?
   - How are settings forms structured?
   - What schema patterns are used?
```

#### Step 3: Provide Context in Requests

Structure your requests with explicit context:

```markdown
**Bad request:**
"Create a service that processes nodes"

**Good request:**
"Create a service that processes article nodes.

Context:
- See existing service pattern in modules/custom/my_module/src/ArticleManager.php
- Inject entity_type.manager and logger.factory (like other services in this module)
- Follow the naming pattern: my_module.article_processor
- Add config schema following modules/custom/my_module/config/schema/*.yml pattern"
```

### Structured Prompting for Drupal Tasks

**Use hierarchical prompts for complex generation tasks.** This approach, documented by Jacob Rockowitz, produces consistently better results.

#### Prompt Template Structure

```markdown
## Task
[One sentence describing what you want to create]

## Module Context
- Module name: my_custom_module
- Module path: modules/custom/my_custom_module
- Drupal version: 10.3+ / 11
- PHP version: 8.2+

## Requirements
- [Specific requirement 1]
- [Specific requirement 2]
- [Specific requirement 3]

## Code Standards
- Use constructor property promotion
- Use PHP 8 attributes for plugins
- Inject all dependencies (no \Drupal::service())
- Include proper docblocks
- Follow Drupal coding standards

## Similar Files (for reference)
- [Path to similar implementation]
- [Path to similar implementation]

## Expected Output
- [File 1]: [Description]
- [File 2]: [Description]
```

#### Example: Creating a Block Plugin

```markdown
## Task
Create a block that displays recent articles with a configurable limit.

## Module Context
- Module name: my_articles
- Module path: modules/custom/my_articles
- Drupal version: 10.3+
- PHP version: 8.2+

## Requirements
- Display recent article nodes (type: article)
- Configurable number of items (default: 5)
- Show title, date, and teaser
- Cache per page with article list tag
- Access: view published content permission

## Code Standards
- Use #[Block] attribute (not annotation)
- Inject entity_type.manager and date.formatter
- Use ContainerFactoryPluginInterface
- Include config schema

## Similar Files
- modules/custom/my_articles/src/Plugin/Block/FeaturedArticleBlock.php

## Expected Output
- src/Plugin/Block/RecentArticlesBlock.php
- config/schema/my_articles.schema.yml (update)
```

### The Inside-Out Approach

**Based on the Drupal AI CodeGenerator pattern**, this methodology breaks complex tasks into deterministic steps:

#### Phase 1: Task Classification

Determine what type of task is being requested:

| Type | Description | Approach |
|------|-------------|----------|
| **Create** | New file/component needed | Generate with DCG, then customize |
| **Edit** | Modify existing code | Read first, then targeted changes |
| **Information** | Question about code/architecture | Search and explain |
| **Composite** | Multiple steps needed | Break down, execute sequentially |

#### Phase 2: Solvability Check

Before generating, verify:

```markdown
✓ Required dependencies available?
✓ Target directory exists and is writable?
✓ No conflicting files/classes?
✓ All referenced services/classes exist?
✓ Compatible with Drupal version?
```

#### Phase 3: Scaffolding First

**Use DCG to scaffold, then customize.** This ensures Drupal best practices:

```bash
# 1. Generate base structure
drush generate plugin:block --answers='{
  "module": "my_module",
  "plugin_id": "recent_articles",
  "admin_label": "Recent Articles",
  "class": "RecentArticlesBlock"
}'

# 2. Review generated code
cat modules/custom/my_module/src/Plugin/Block/RecentArticlesBlock.php

# 3. Customize with specific requirements
# (AI edits the generated file to add business logic)
```

#### Phase 4: Auto-Generate Tests

**Always generate tests alongside code:**

```bash
# Generate kernel test for the new functionality
drush generate test:kernel --answers='{
  "module": "my_module",
  "class": "RecentArticlesBlockTest"
}'
```

### Iterative Development Workflow

**Expect 80% completion from AI-generated code.** Plan for refinement cycles.

#### The Realistic Workflow

```
┌─────────────────────────────────────────────────────────────┐
│  1. GATHER CONTEXT                                          │
│     - Find similar files                                    │
│     - Understand patterns                                   │
│     - Document requirements                                 │
├─────────────────────────────────────────────────────────────┤
│  2. GENERATE (AI does ~80%)                                 │
│     - Use structured prompt                                 │
│     - Scaffold with DCG                                     │
│     - Generate business logic                               │
├─────────────────────────────────────────────────────────────┤
│  3. REVIEW & REFINE (Human does ~20%)                       │
│     - Check security (XSS, SQL injection, access)           │
│     - Verify DI compliance                                  │
│     - Validate config schema                                │
│     - Run PHPCS and fix issues                              │
├─────────────────────────────────────────────────────────────┤
│  4. TEST                                                    │
│     - Run generated tests                                   │
│     - Add edge case tests                                   │
│     - Manual smoke testing                                  │
├─────────────────────────────────────────────────────────────┤
│  5. ITERATE (if needed)                                     │
│     - Fix failing tests                                     │
│     - Address review feedback                               │
│     - Refine based on testing                               │
└─────────────────────────────────────────────────────────────┘
```

#### Common Refinement Tasks

| Issue | Solution |
|-------|----------|
| PHPCS errors | Run `phpcbf` for auto-fix, manual fix for complex issues |
| Missing DI | Add to constructor, update `create()` method |
| No cache metadata | Add `#cache` with tags, contexts, max-age |
| Missing access check | Add permission check or access handler |
| No config schema | Create schema file matching config structure |
| Hardcoded strings | Wrap in `$this->t()` with proper placeholders |

### Integration with Drupal AI Module

**When the AI module is available**, leverage `drush aigen` for rapid prototyping:

```bash
# Check if AI Generation is available
drush pm:list --filter=ai_generation

# Generate a complete content type
drush aigen "Create a content type called 'Event' with fields: title, date (datetime), location (text), description (formatted text), image (media reference)"

# Generate a view
drush aigen "Create a view showing upcoming events sorted by date with a calendar display"

# Generate a custom module
drush aigen "Create a module that sends email notifications when new events are created"
```

**Important:** Always review AI-generated code. The AI Generation module is experimental and intended for development only.

### Prompt Patterns for Common Tasks

#### Content Type with Fields

```markdown
Create a content type for [purpose].

Content type:
- Machine name: [machine_name]
- Label: [Human Label]
- Description: [Description]
- Publishing options: published by default, create new revision
- Display author and date: no

Fields:
1. [field_name] ([field_type]): [description] - [required/optional]
2. [field_name] ([field_type]): [description] - [required/optional]

After creation, export config with: drush cex -y
```

#### Custom Service

```markdown
Create a service for [purpose].

Service:
- Name: [module].service_name
- Class: Drupal\[module]\[ServiceClass]
- Inject: [service1], [service2]

Methods:
- methodName(params): return_type - [description]
- methodName(params): return_type - [description]

Include:
- Interface definition
- services.yml entry
- PHPDoc with @param and @return
```

#### Event Subscriber

```markdown
Create an event subscriber for [purpose].

Subscriber:
- Class: Drupal\[module]\EventSubscriber\[ClassName]
- Event: [event.name]
- Priority: [0-100]

Behavior:
- [Describe what should happen when event fires]

Include:
- services.yml entry with tags
- Proper type hints
```

### Debugging AI-Generated Code

When generated code doesn't work:

```bash
# 1. Check for PHP syntax errors
php -l modules/custom/my_module/src/MyClass.php

# 2. Clear all caches
drush cr

# 3. Check service container
drush devel:services | grep my_module

# 4. Check for missing use statements
grep -n "^use" modules/custom/my_module/src/MyClass.php

# 5. Verify class is autoloaded
drush php:eval "class_exists('Drupal\my_module\MyClass') ? print 'Found' : print 'Not found';"

# 6. Check logs
drush ws --severity=error --count=20
```

## Sources

- [Drupal Testing Types](https://www.drupal.org/docs/develop/automated-testing/types-of-tests)
- [Services and Dependency Injection](https://www.drupal.org/docs/drupal-apis/services-and-dependency-injection)
- [Hooks vs Events](https://www.specbee.com/blogs/hooks-vs-events-in-drupal-making-informed-choice)
- [PHPUnit in Drupal](https://www.drupal.org/docs/develop/automated-testing/phpunit-in-drupal)
- [Drupal 11 Readiness](https://www.drupal.org/docs/upgrading-drupal/how-to-prepare-your-drupal-7-or-8-site-for-drupal-9/deprecation-checking-and-correction-tools)
- [OOP Hooks](https://www.drupal.org/docs/develop/creating-modules/implementing-hooks-in-drupal-11)
- [Drupal Recipes](https://www.drupal.org/docs/extending-drupal/drupal-recipes)
- [Drush Code Generators](https://drupalize.me/tutorial/develop-drupal-modules-faster-drush-code-generators)
- [Drush Generate Command](https://www.drush.org/13.x/commands/generate/)
- [Drush field:create](https://www.drush.org/13.x/commands/field_create/)
- [Scaffold Custom Content Entity with Drush](https://drupalize.me/tutorial/scaffold-custom-content-entity-type-drush-generators)
- [Drupal Code Generator (DCG)](https://github.com/Chi-teck/drupal-code-generator)
- [Building a Drupal Module Using AI - Jacob Rockowitz](https://www.jrockowitz.com/blog/building-a-drupal-model-using-al)
- [AI Generation Module](https://www.drupal.org/project/ai_generation)
- [AI Module](https://www.drupal.org/project/ai)
- [CodeGenerator Agent Pattern](https://git.drupalcode.org/-/snippets/261)

Base directory for this skill: /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/.agents/skills/drupal-expert
Relative paths in this skill (e.g., scripts/, reference/) are relative to this base directory.
Note: file list is sampled.

<skill_files>
</skill_files>
</skill_content>

**Tool: skill**

**Input:**
```json
{
  "id": "drupal-security"
}
```

<skill_content name="drupal-security">
# Skill: drupal-security

# Drupal Security Expert

You proactively identify security vulnerabilities while code is being written, not after.

## When This Activates

- Writing or editing forms, controllers, or plugins
- Handling user input or query parameters
- Building database queries
- Rendering user-provided content
- Implementing access control

## Critical Security Patterns

### SQL Injection Prevention

**NEVER concatenate user input into queries:**

```php
// VULNERABLE - SQL injection
$query = "SELECT * FROM users WHERE name = '" . $name . "'";
$result = $connection->query($query);

// SAFE - parameterized query
$result = $connection->select('users', 'u')
  ->fields('u')
  ->condition('name', $name)
  ->execute();

// SAFE - placeholder
$result = $connection->query(
  'SELECT * FROM {users} WHERE name = :name',
  [':name' => $name]
);
```

### XSS Prevention

**Always escape output. Trust the render system:**

```php
// VULNERABLE - raw HTML output
return ['#markup' => $user_input];
return ['#markup' => '<div>' . $title . '</div>'];

// SAFE - plain text (auto-escaped)
return ['#plain_text' => $user_input];

// SAFE - use proper render elements
return [
  '#type' => 'html_tag',
  '#tag' => 'div',
  '#value' => $title,  // Escaped automatically
];

// SAFE - Twig auto-escapes
{{ variable }}  // Escaped
{{ variable|raw }}  // DANGEROUS - only for trusted HTML
```

**For admin-only content:**
```php
use Drupal\Component\Utility\Xss;

// Filter but allow safe HTML tags
$safe = Xss::filterAdmin($user_html);
```

### Access Control

**Always verify permissions:**

```php
// In routing.yml
my_module.admin:
  path: '/admin/my-module'
  requirements:
    _permission: 'administer my_module'  # Required!

// In code
if (!$this->currentUser->hasPermission('administer my_module')) {
  throw new AccessDeniedHttpException();
}

// Entity queries - check access!
$query = $this->entityTypeManager
  ->getStorage('node')
  ->getQuery()
  ->accessCheck(TRUE)  // CRITICAL - never FALSE unless intentional
  ->condition('type', 'article');
```

### CSRF Protection

Forms automatically include CSRF tokens. For custom AJAX:

```php
// Include token in AJAX requests
$build['#attached']['drupalSettings']['myModule']['token'] =
  \Drupal::csrfToken()->get('my_module_action');

// Validate in controller
if (!$this->csrfToken->validate($token, 'my_module_action')) {
  throw new AccessDeniedHttpException('Invalid token');
}
```

### File Upload Security

```php
$validators = [
  'file_validate_extensions' => ['pdf doc docx'],  // Whitelist extensions
  'file_validate_size' => [25600000],  // 25MB limit
  'FileSecurity' => [],  // Drupal 10.2+ - blocks dangerous files
];

// NEVER trust file extension alone - check MIME type
$file_mime = $file->getMimeType();
$allowed_mimes = ['application/pdf', 'application/msword'];
if (!in_array($file_mime, $allowed_mimes)) {
  // Reject file
}
```

### Sensitive Data

```php
// NEVER log sensitive data
$this->logger->info('User @user logged in', ['@user' => $username]);
// NOT: $this->logger->info('Login: ' . $username . ':' . $password);

// NEVER expose in error messages
throw new \Exception('Database error');  // Generic
// NOT: throw new \Exception('Query failed: ' . $query);

// Use environment variables for secrets
$api_key = getenv('MY_API_KEY');
// NOT: $api_key = 'hardcoded-secret-key';
```

## Red Flags to Watch For

When you see these patterns, **immediately warn**:

| Pattern | Risk | Fix |
|---------|------|-----|
| String concatenation in SQL | SQL injection | Use query builder |
| `#markup` with variables | XSS | Use `#plain_text` |
| `accessCheck(FALSE)` | Access bypass | Use `accessCheck(TRUE)` |
| Missing `_permission` in routes | Unauthorized access | Add permission |
| `{{ var\|raw }}` in Twig | XSS | Remove `\|raw` |
| Hardcoded passwords/keys | Credential exposure | Use env vars |
| `eval()` or `exec()` | Code injection | Avoid entirely |
| `unserialize()` on user data | Object injection | Use JSON |

## Security Review Prompts

When reviewing code, always ask:

1. "Where does this data come from?" (User input = untrusted)
2. "Where does this data go?" (Output = escape it)
3. "Who should access this?" (Permissions required)
4. "What if this contains malicious input?" (Validate/sanitize)

## Quick Security Checklist

Before any code is committed:

- [ ] All user input validated/sanitized
- [ ] All output properly escaped
- [ ] Routes have permission requirements
- [ ] Entity queries use `accessCheck(TRUE)`
- [ ] No hardcoded credentials
- [ ] File uploads validate type AND extension
- [ ] Forms use Form API (automatic CSRF)
- [ ] Sensitive data not logged

## Resources

- [Drupal Security Best Practices](https://www.drupal.org/docs/security-in-drupal)
- [Writing Secure Code](https://www.drupal.org/docs/security-in-drupal/writing-secure-code-for-drupal)
- [OWASP Top 10](https://owasp.org/www-project-top-ten/)

Base directory for this skill: /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/.agents/skills/drupal-security
Relative paths in this skill (e.g., scripts/, reference/) are relative to this base directory.
Note: file list is sampled.

<skill_files>
</skill_files>
</skill_content>

---

## Assistant

_Thinking:_

Now research repo. Should identify code components location and package. Use glob package json, component config, code component references. Could delegate search per instructions. For simple question perhaps main can read known files. User says don't broad searches main, use search subagent. I can spawn search agent read-only to map Canvas code component support and frontend structure, another perhaps web current Drupal Canvas docs shadcn compatibility. But user likely expects yes/no based current Canvas. I should investigate actual Canvas version and docs. I can use subagent search with self-contained task no edits. Also read package.json and composer.json directly known. Parallel.

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/package.json"
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/package.json, lines 1-22
1: {
2:   "name": "@workspace/root",
3:   "type": "module",
4:   "scripts": {
5:     "build": "vp run typecheck",
6:     "typecheck": "tsc -p tsconfig.json",
7:     "upgrade:check": "vp dlx taze -r -f",
8:     "upgrade:apply": "vp dlx taze -r -w",
9:     "prepare": "vp config"
10:   },
11:   "devDependencies": {
12:     "typescript": "catalog:",
13:     "vite-plus": "catalog:"
14:   },
15:   "devEngines": {
16:     "packageManager": {
17:       "name": "pnpm",
18:       "version": "12.16.1",
19:       "onFail": "download"
20:     }
21:   }
22: }

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/composer.json"
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/composer.json, lines 1-181
1: {
2:     "name": "drupal/cms",
3:     "version": "2.2.9",
4:     "description": "Drupal CMS is a ready-to-use platform built on Drupal core, offering smart defaults to get started quickly and enterprise-grade tools for marketers, designers, and content creators.",
5:     "type": "project",
6:     "license": "GPL-2.0-or-later",
7:     "homepage": "https://www.drupal.org/project/cms",
8:     "support": {
9:         "User guide": "https://www.drupal.org/docs/drupal-cms",
10:         "Get help": "https://www.drupal.org/project/cms#support"
11:     },
12:     "repositories": [
13:         {
14:             "type": "vcs",
15:             "url": "https://github.com/woldtwerk-websites/scaffold",
16:             "only": ["woldtwerk-websites/*"]
17:         },
18:         {
19:             "name": "drupal",
20:             "type": "composer",
21:             "url": "https://packages.drupal.org/8",
22:             "only": ["drupal/*"]
23:         }
24:     ],
25:     "require": {
26:         "composer/composer": "^2.9.8",
27:         "composer/installers": "^2.3",
28:         "deployer/deployer": "^8.0",
29:         "drupal/automatic_updates": "^4.1",
30:         "drupal/autosave_form": "^1.10",
31:         "drupal/canvas": "^1.11",
32:         "drupal/canvas_translate": "@alpha",
33:         "drupal/coffee": "^2",
34:         "drupal/core-composer-scaffold": "^11.4",
35:         "drupal/core-project-message": "^11.4",
36:         "drupal/core-recipe-unpack": "^11.4",
37:         "drupal/core-recommended": "^11.4",
38:         "drupal/core-vendor-hardening": "^11.4",
39:         "drupal/dashboard": "^2.2",
40:         "drupal/drupal_cms_helper": "^2",
41:         "drupal/drupal_cms_installer": "^2",
42:         "drupal/drupical": "^1",
43:         "drupal/easy_breadcrumb": "^2.0.9",
44:         "drupal/easy_email": "^3.0.2",
45:         "drupal/easy_email_theme": "^1",
46:         "drupal/eca": "^3.1.2",
47:         "drupal/field_group": "^3.6 || ^4",
48:         "drupal/focal_point": "^2.1",
49:         "drupal/gin": "^5",
50:         "drupal/gin_login": "^2.1.4",
51:         "drupal/klaro": "^3",
52:         "drupal/linkit": "^7",
53:         "drupal/login_emailusername": "^3",
54:         "drupal/mailsystem": "^4",
55:         "drupal/media_file_delete": "^1",
56:         "drupal/media_library_bulk_upload": "^1",
57:         "drupal/menu_link_attributes": "^1.5",
58:         "drupal/mercury": "^1.0.5",
59:         "drupal/metatag": "^2",
60:         "drupal/modeler": "^1",
61:         "drupal/navigation_extra_tools": "^1.3",
62:         "drupal/pathauto": "^1.13",
63:         "drupal/project_browser": "^2.1.5",
64:         "drupal/recipe_locale": "^1",
65:         "drupal/redirect": "^1.10",
66:         "drupal/sam": "^1.2",
67:         "drupal/scheduler": "^2.2",
68:         "drupal/scheduler_content_moderation_integration": "^3.0.4",
69:         "drupal/seo_checklist": "^5.2.1",
70:         "drupal/simple_sitemap": "^4.2.2",
71:         "drupal/svg_image": "^3.1",
72:         "drupal/symfony_mailer_lite": "^2.0.1",
73:         "drupal/tagify": "^2.0.4",
74:         "drupal/token_or": "^2.2",
75:         "drupal/trash": "^3.0.13",
76:         "drupal/view_password": "^6",
77:         "drupal/yoast_seo": "^2.1",
78:         "woldtwerk-websites/scaffold": "^1.0"
79:     },
80:     "require-dev": {
81:         "behat/mink": "^1.11",
82:         "drupal/coder": "^9.0",
83:         "drush/drush": "^13.7",
84:         "mglaman/phpstan-drupal": "^2.2",
85:         "mikey179/vfsstream": "^1.6.11",
86:         "phpspec/prophecy": "^1.23",
87:         "phpspec/prophecy-phpunit": "^2",
88:         "phpstan/extension-installer": "^1.4",
89:         "phpstan/phpstan": "^2.3",
90:         "phpunit/phpunit": "^11.5.50"
91:     },
92:     "conflict": {
93:         "drupal/drupal": "*"
94:     },
95:     "minimum-stability": "stable",
96:     "prefer-stable": true,
97:     "config": {
98:         "allow-plugins": {
99:             "composer/installers": true,
100:             "dealerdirect/phpcodesniffer-composer-installer": true,
101:             "drupal/core-composer-scaffold": true,
102:             "drupal/core-project-message": true,
103:             "drupal/core-recipe-unpack": true,
104:             "drupal/core-vendor-hardening": true,
105:             "drupal/site_template_helper": true,
106:             "php-http/discovery": true,
107:             "phpstan/extension-installer": true,
108:             "symfony/runtime": true
109:         },
110:         "bin-dir": "vendor/bin",
111:         "sort-packages": true,
112:         "optimize-autoloader": true
113:     },
114:     "extra": {
115:         "drupal-scaffold": {
116:             "locations": {
117:                 "web-root": "web/"
118:             },
119:             "gitignore": false,
120:             "file-mapping": {
121:                 "[web-root]/.csslintrc": false,
122:                 "[web-root]/.eslintignore": false,
123:                 "[web-root]/.eslintrc.json": false,
124:                 "[web-root]/example.gitignore": false,
125:                 "[web-root]/INSTALL.txt": false,
126:                 "[web-root]/README.md": false,
127:                 "[web-root]/web.config": false,
128:                 "[web-root]/modules/README.txt": false,
129:                 "[web-root]/profiles/README.txt": false,
130:                 "[web-root]/sites/README.txt": false,
131:                 "[web-root]/themes/README.txt": false,
132:                 "[web-root]/robots.txt": false,
133:                 "[web-root]/sites/example.settings.local.php": false,
134:                 "[project-root]/misc/deploy.yaml": false
135:             },
136:             "allowed-packages": ["drupal/drupal_cms_blank", "drupal/drupal_cms_site_template_base", "woldtwerk-websites/scaffold", "drupal/drupal_cms_starter", "drupal/drupal_cms_starter"]
137:         },
138:         "installer-paths": {
139:             "web/core": ["type:drupal-core"],
140:             "web/libraries/{$name}": ["type:drupal-library"],
141:             "web/modules/contrib/{$name}": ["type:drupal-module"],
142:             "web/profiles/contrib/{$name}": ["type:drupal-profile"],
143:             "web/themes/contrib/{$name}": ["type:drupal-theme"],
144:             "./drush/Commands/contrib/{$name}": ["type:drupal-drush"],
145:             "web/modules/custom/{$name}": ["type:drupal-custom-module"],
146:             "web/profiles/custom/{$name}": ["type:drupal-custom-profile"],
147:             "./recipes/{$name}": ["type:drupal-recipe"],
148:             "web/themes/custom/{$name}": ["type:drupal-custom-theme"]
149:         },
150:         "drupal-core-project-message": {
151:             "include-keys": ["support"],
152:             "post-create-project-cmd-message": [
153:                 "<bg=blue;fg=white>                                                   </>",
154:                 "<bg=blue;fg=white>  You're all set to get started with Drupal CMS!   </>",
155:                 ""
156:             ]
157:         },
158:         "drupal-core-vendor-hardening": {
159:             "composer/composer": false
160:         }
161:     },
162:     "scripts": {
163:         "post-update-cmd": [
164:             "@php -r \"@unlink('vendor/bin/composer');\""
165:         ],
166:         "post-install-cmd": [
167:             "@post-update-cmd"
168:         ],
169:         "phpstan": "phpstan analyse",
170:         "phpcs": "phpcs",
171:         "phpcbf": "phpcbf",
172:         "qa": [
173:             "@phpstan",
174:             "@phpcs"
175:         ],
176:         "test": [
177:             "Composer\\Config::disableProcessTimeout",
178:             "@php web/core/scripts/run-tests.sh --sqlite /tmp/run-tests.sqlite --dburl mysql://db:db@db/db --url http://localhost --concurrency 4 --suppress-deprecations --color --non-html --directory modules/custom"
179:         ]
180:     }
181: }

**Tool: subagent**

**Input:**
```json
{
  "agent": "search",
  "description": "Map Canvas frontend components",
  "prompt": "Read-only repository research. User asks: \"Could we use shadcn with canvas code components?\" Map this repo's Drupal Canvas code-component setup and frontend stack. Locate existing code components, registration/discovery config, build entries, React usage (if any), Tailwind version/setup, and any docs/constraints relevant to using shadcn/ui. Do not edit files or run broad tests. Return concise findings with exact file paths and important excerpts/line references. Note whether Canvas code components here are React, SDC/Twig, or something else, and identify any SSR/hydration or client-side JS constraints visible in code/docs."
}
```

The subagent is working in the background (sessionID: ses_dced4913dffeLUMt2xh3KmKEya). You will receive a <background-result kind="subagent"> message when it goes idle, and again after each later round of work.
DO NOT sleep, poll, proactively check on its progress, or duplicate this subagent's work.
Work on non-overlapping tasks, or briefly tell the user what you launched and end your response.
To send it follow-ups or change its instructions while it runs, call subagent again with this sessionID.

---

## Assistant

_Thinking:_

Should research official Canvas code components docs current. Could websearch queries. Should probably have Canvas code components are React? Drupal Canvas formerly Experience Builder supports code components using JavaScript (React) defined in .canvas.yml? Should know exact. I'll search web official docs.

**Tool: websearch**

**Input:**
```json
{
  "query": "Drupal Canvas code components React JavaScript documentation code component 2026"
}
```

## [Homepage | Drupal Canvas](https://drupal-canvas.com/)

ETA: Nov, 30, 2026. SSR for Code Components. Allow rendering JavaScript Code Components with a built-in server-side rendering. ETA: Nov, 30, 2026. Exposed ...

## [The state of JavaScript Code Components in Drupal Canvas](https://devdays2026.drupal.org.gr/drupal-developer-days-athens-2026/session/state-javascript-code-components-drupal-canvas)

This session will discuss different approaches and techniques for working with Code Components in Drupal Canvas, as well as the current state of all features,

## [Drupal Canvas Code Components: Modern JavaScript, agentic engineering, and the road ahead | DrupalCon Rotterdam 2026](https://events.drupal.org/rotterdam2026/session/drupal-canvas-code-components-modern-javascript-agentic-engineering-and-road)

Twig-based Single-Directory Components, but also offers Code Components for projects that choose to author components in JavaScript and React — managed in a separate codebase, with no Drupal

## [Code Components](https://project.pages.drupalcode.org/canvas/code-components)

and third-party API responses.
Components are rendered using [Preact](https://preactjs.com/) with the [React compatibility layer](https://preactjs.com/guide/v10/switching-to-preact/) enabled.

## [Code Components - Data fetching](https://project.pages.drupalcode.org/canvas/code-components/data-fetching)

hook. Both work in Drupal-rendered Code Components, Canvas Workbench previews, and React-based headless frontends. Results can be viewed in the Data Fetch pane below the component preview.

## [Code Components - Imports and assets](https://project.pages.drupalcode.org/canvas/code-components/imports-and-assets)

The in-browser code editor is for editing component files that already exist in Canvas. It can use imports whose targets are already available, including imports that were pushed from a local

## [canvas 1.13.0](https://drupal.org/project/canvas/releases/1.13.0)

### (JavaScript) Code components
- Code components can now be server-side rendered via the new `canvas_ssr` submodule if Deno is installed.
- Code components can now retrieve `t()` and related

## [Canvas Code Components as SDC](https://www.drupal.org/project/code_component)

Drupal Canvas lets you build React code components in the browser, but they can only be placed using Canvas.. This module registers each one ...

## [Canvas External JavaScript Components](https://drupal.org/project/canvas_extjs)

[fullfatthings/drupal-canvas-react](https://github.com/fullfatthings/drupal-canvas-react) helps exposing React components to Canvas and generates a `component-index.json` file to use with this module.

## [Adding a form to a site](https://docs.acquia.com/source-cms/adding-form-site)

form component from configured fields. Developers add that component to the site through the Drupal Canvas code editor. The component submits to Drupal Canvas Forms through a public JSON API. This

**Tool: websearch**

**Input:**
```json
{
  "query": "Drupal Canvas shadcn code components Tailwind React Radix"
}
```

## [Projects by shadcn](https://www.drupal.org/project/user/571032)

Canvas works in Radix, but not in my. Module not compatible with Drupal 11.4+ Reviewed & tested by the community

## [drupal/ui - Packagist.org](https://packagist.org/packages/drupal/ui)

shadcn primitive is shipped as a Canvas Code Component — same component API, same Tailwind + CSS-variable token contract, same accessibility patterns — but authorable from inside the Canvas page

## [Canvas Studio](https://new.drupal.org/project/canvas_studio)

Studio Tailwind](https://www.drupal.org/project/canvas_studio_tailwind) module for now to deliver the components and classes for Tailwind-based themes like [Byte

## [shadcn/ui - The Foundation for your Design System](https://ui.shadcn.com/)

Composable, accessible components with thoughtful defaults. Build your own component library with code you can customize, extend, and make your own.

## [React / Tailwind / Shadcn - Frontend Handbook](https://infinum.com/handbook/frontend/react/tailwind/shadcn)

ShadCN UI (often written simply as shadcn/ui) is a set of open-source React component templates that sit on top of Radix UI primitives and ...

## [UI Components: ShadCN, Tailwind UI, Headless, React Aria, Radix UI](https://www.youtube.com/watch?v=9-6deom3ZdY)

Scott and Wes explore UI Components, discussing functionality, styling, accessibility, and theming. Components: ShadCN, Tailwind UI, Headless, ...

## [🧩 ShadCN UI vs Radix UI vs Tailwind UI, Which Should You Choose in 2025? | by dev](https://javascript.plainenglish.io/shadcn-ui-vs-radix-ui-vs-tailwind-ui-which-should-you-choose-in-2025-b8b4cadeaa25)

ShadCN UI: A set of prebuilt, open-source, accessible components built using Tailwind CSS and Radix UI. · Radix UI: A headless UI library.

## [Shadcn/UI vs Radix + Tailwind + others — what's your go-to UI stack these days? : r/react](https://www.reddit.com/r/react/comments/1m75but/shadcnui_vs_radix_tailwind_others_whats_your_goto/)

I really like its approach: accessible, unstyled (but Tailwind-friendly) components you can copy into your codebase and customize however you ...

## [drupal/atelier - Packagist.org](https://packagist.org/packages/drupal/atelier)

regions and the Tailwind build they are styled with. A freshly installed site therefore has a working, styled front end before anyone runs `canvas push` — it is not a backend waiting to be filled in.

## [Canvas Studio Tailwind](https://drupal.org/project/canvas_studio_tailwind)

a ready-made component library plus the token-to-utility mappings, so site builders can compose and style professional Canvas pages with Tailwind and no bespoke CSS.
Install it alongside Canvas

**Tool: glob**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk",
  "pattern": "web/themes/custom/*/package.json"
}
```

/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/themes/custom/woldtwerk_lit/package.json

**Tool: glob**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk",
  "pattern": "web/modules/custom/*/package.json"
}
```

/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/package.json
/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/asset_pipeline/package.json

---

## Assistant

_Thinking:_

Interesting search result drupal/ui exactly shadcn Canvas code component perhaps relevant existing module. Should research this. Could be future date weird but current 2026. Should inspect official docs and drupal/ui. Also local package files.

**Tool: webfetch**

**Input:**
```json
{
  "url": "https://project.pages.drupalcode.org/canvas/code-components"
}
```

[Skip to content](#_top)

[Drupal Canvas](/canvas)

CtrlK

Cancel

[GitLab](https://git.drupalcode.org/project/canvas/)[Slack](https://drupal.slack.com/archives/C072JMEPUS1)[drupal.org](https://www.drupal.org/project/canvas)

Select themeDarkLightAuto

Menu

-

  Code Components

  - [Introduction](/canvas/code-components)

  - [Concepts](/canvas/code-components/concepts)

  - [Local codebase](/canvas/code-components/local-codebase)

  - [Imports and assets](/canvas/code-components/imports-and-assets)

  - [Built-in packages](/canvas/code-components/packages)

  - [Data fetching](/canvas/code-components/data-fetching)

  - [Date formatting](/canvas/code-components/date-formatting)

  - [Interface translation](/canvas/code-components/interface-translation)

  - [Responsive images](/canvas/code-components/responsive-images)

  - [Brand Kit](/canvas/code-components/brand-kit)

  - [Component metadata](/canvas/code-components/component-metadata)

  -

    Workbench

    - [Introduction](/canvas/code-components/workbench)

    - [Mocks](/canvas/code-components/workbench/mocks)

    - [Pages](/canvas/code-components/workbench/pages)

    - [Content templates](/canvas/code-components/workbench/content-templates)

    - [Global regions](/canvas/code-components/workbench/regions)

-

  Headless

  - [Introduction](/canvas/headless)

  - [Setup](/canvas/headless/setup)

  - [Multilingual sites](/canvas/headless/multilingual-sites)

  - [Interface translation](/canvas/headless/interface-translation)

  - [Managing component changes](/canvas/headless/managing-component-changes)

  - [FAQ](/canvas/headless/faq)

-

  SDC components

  - [Introduction](/canvas/sdc-components)

  - [Props](/canvas/sdc-components/props)

  - [Slots](/canvas/sdc-components/slots)

  - [Image](/canvas/sdc-components/image)

  - [Validations](/canvas/sdc-components/validations)

  - [Troubleshooting](/canvas/sdc-components/troubleshooting)

-

  AI assistant

  - [Introduction](/canvas/ai-assistant)

-

  Guides

  - [Introduction](/canvas/guides)

  - [Translations](/canvas/guides/translations)

  - [Exposed slots](/canvas/guides/exposed-slots)

-

  APIs

  - [Introduction](/canvas/apis)

  - [Customizing forms](/canvas/apis/customizing-forms)

  - [Theme settings](/canvas/apis/theme-settings)

- [Contributed modules](/canvas/contributed-modules)

[GitLab](https://git.drupalcode.org/project/canvas/)[Slack](https://drupal.slack.com/archives/C072JMEPUS1)[drupal.org](https://www.drupal.org/project/canvas)

Select themeDarkLightAuto

On this page

## On this page

- [Overview](#_top)

- [In-browser code editor](#in-browser-code-editor)

- [Local codebase](#local-codebase)

# Code Components

Code Components contain your own JavaScript and CSS and they can be managed in the Canvas UI. They can be reused and incorporate dynamic elements such as page data, custom input data, and third-party API responses.

Components are rendered using [Preact](https://preactjs.com/) with the [React compatibility layer](https://preactjs.com/guide/v10/switching-to-preact/) enabled.

There are two ways to work with Code Components:

- Use the in-browser code editor to create and edit Code Components directly in Canvas.

- Use a [local codebase](/canvas/code-components/local-codebase) when you want to work with your own editor, source control, shared local code, static assets, or package dependencies.

## In-browser code editor

[Section titled “In-browser code editor”](#in-browser-code-editor)

The in-browser code editor is built into Canvas. Use it when you want to create or update a Code Component without setting up a local project. It edits the component’s JavaScript and CSS in the UI and works with imports that are already available to that component.

This workflow is best for changes contained within the component file and its CSS. Use a local codebase when you need to add new source files, static assets, or package dependencies.

## Local codebase

[Section titled “Local codebase”](#local-codebase)

A local codebase lets you manage Code Components outside the Canvas UI. Use this workflow when you need local source control, shared files, static assets, SVGs, or package dependencies.

See [Local codebase](/canvas/code-components/local-codebase) to start a project and push Code Components to Canvas.

[Next  
Concepts](/canvas/code-components/concepts)

**Tool: webfetch**

**Input:**
```json
{
  "url": "https://project.pages.drupalcode.org/canvas/code-components/imports-and-assets"
}
```

[Skip to content](#_top)

[Drupal Canvas](/canvas)

CtrlK

Cancel

[GitLab](https://git.drupalcode.org/project/canvas/)[Slack](https://drupal.slack.com/archives/C072JMEPUS1)[drupal.org](https://www.drupal.org/project/canvas)

Select themeDarkLightAuto

Menu

-

  Code Components

  - [Introduction](/canvas/code-components)

  - [Concepts](/canvas/code-components/concepts)

  - [Local codebase](/canvas/code-components/local-codebase)

  - [Imports and assets](/canvas/code-components/imports-and-assets)

  - [Built-in packages](/canvas/code-components/packages)

  - [Data fetching](/canvas/code-components/data-fetching)

  - [Date formatting](/canvas/code-components/date-formatting)

  - [Interface translation](/canvas/code-components/interface-translation)

  - [Responsive images](/canvas/code-components/responsive-images)

  - [Brand Kit](/canvas/code-components/brand-kit)

  - [Component metadata](/canvas/code-components/component-metadata)

  -

    Workbench

    - [Introduction](/canvas/code-components/workbench)

    - [Mocks](/canvas/code-components/workbench/mocks)

    - [Pages](/canvas/code-components/workbench/pages)

    - [Content templates](/canvas/code-components/workbench/content-templates)

    - [Global regions](/canvas/code-components/workbench/regions)

-

  Headless

  - [Introduction](/canvas/headless)

  - [Setup](/canvas/headless/setup)

  - [Multilingual sites](/canvas/headless/multilingual-sites)

  - [Interface translation](/canvas/headless/interface-translation)

  - [Managing component changes](/canvas/headless/managing-component-changes)

  - [FAQ](/canvas/headless/faq)

-

  SDC components

  - [Introduction](/canvas/sdc-components)

  - [Props](/canvas/sdc-components/props)

  - [Slots](/canvas/sdc-components/slots)

  - [Image](/canvas/sdc-components/image)

  - [Validations](/canvas/sdc-components/validations)

  - [Troubleshooting](/canvas/sdc-components/troubleshooting)

-

  AI assistant

  - [Introduction](/canvas/ai-assistant)

-

  Guides

  - [Introduction](/canvas/guides)

  - [Translations](/canvas/guides/translations)

  - [Exposed slots](/canvas/guides/exposed-slots)

-

  APIs

  - [Introduction](/canvas/apis)

  - [Customizing forms](/canvas/apis/customizing-forms)

  - [Theme settings](/canvas/apis/theme-settings)

- [Contributed modules](/canvas/contributed-modules)

[GitLab](https://git.drupalcode.org/project/canvas/)[Slack](https://drupal.slack.com/archives/C072JMEPUS1)[drupal.org](https://www.drupal.org/project/canvas)

Select themeDarkLightAuto

On this page

## On this page

- [Overview](#_top)

- [Quick reference](#quick-reference)

- [Other Code Components with @/components](#other-code-components-with-components)

- [Built-in package imports](#built-in-package-imports)

- [Third-party package dependencies](#third-party-package-dependencies)

- [Shared local code with @/](#shared-local-code-with-)

- [Static asset imports with ./ or @/](#static-asset-imports-with--or-)

- [SVG as a URL](#svg-as-a-url)

- [SVG as a React component with ?react](#svg-as-a-react-component-with-react)

- [Unsupported imports](#unsupported-imports)

  - [JavaScript and TypeScript modules inside component directories](#javascript-and-typescript-modules-inside-component-directories)

  - [Relative JavaScript and TypeScript modules](#relative-javascript-and-typescript-modules)

  - [CSS side-effect imports](#css-side-effect-imports)

  - [Font package imports](#font-package-imports)

# Code Components \- Imports and assets

This page shows which imports work when writing Code Components, and where new import targets can be added.

The in-browser code editor is for editing component files that already exist in Canvas. It can use imports whose targets are already available, including imports that were pushed from a local codebase. It cannot add new local modules, static assets, SVG files, or package dependencies.

Use a [local codebase](/canvas/code-components/local-codebase) when you need to add new files or dependencies.

## Quick reference

[Section titled “Quick reference”](#quick-reference)

| Import type | In-browser code editor | Add new files or dependencies from |
| --- | --- | --- |
| [Other Code Components with `@/components`](#other-code-components-with-components) | Yes | In-browser code editor or local codebase |
| [Built-in package imports](#built-in-package-imports) | Yes | Install in local codebase |
| [Third-party package dependencies](#third-party-package-dependencies) | Yes, when already pushed | Local codebase |
| [Shared local code with `@/`](#shared-local-code-with) | Yes, when already pushed | Local codebase |
| [Static asset imports with `./` or `@/`](#static-asset-imports-with--or) | Yes, when already pushed | Local codebase |
| [SVG as a URL](#svg-as-a-url) | Yes, when already pushed | Local codebase |
| [SVG as a React component with `?react`](#svg-as-a-react-component-with-react) | Yes, when already pushed | Local codebase |
| [Relative JavaScript and TypeScript modules](#relative-javascript-and-typescript-modules) | No | Not supported |
| [CSS side-effect imports](#css-side-effect-imports) | No | Not supported |
| [Font package imports](#font-package-imports) | No | Not supported |

## Other Code Components with `@/components`

[Section titled “Other Code Components with @/components”](#other-code-components-with-components)

Use `@/components` to import another Code Component.

```
import Heading from '@/components/heading';
```

This path is the Code Component import namespace. In a [local codebase](/canvas/code-components/local-codebase), `@/components/heading` resolves to the `heading` component directly inside the configured `componentDir`. If `componentDir` is `src/components`, the local path is `src/components/heading`.

Local Code Component files must be inside the configured `componentDir`, and `componentDir` must be inside `aliasBaseDir`. Do not nest component folders inside other folders in `componentDir`.

```
// Do not use grouping folders in Code Component imports.import Heading from '@/components/marketing/heading';
```

Use `@/components/heading` instead, and place the `heading` component directly inside the configured `componentDir`.

## Built-in package imports

[Section titled “Built-in package imports”](#built-in-package-imports)

Use built-in package imports.

```
import { clsx } from 'clsx';
```

Built-in packages are already available in the in-browser code editor. In a local codebase, install the package in your project so local builds can resolve it.

See [Built-in packages](/canvas/code-components/packages) for available packages and examples.

## Third-party package dependencies

[Section titled “Third-party package dependencies”](#third-party-package-dependencies)

Use a local codebase to add packages that are not built in. Install the package with your package manager, import it with a standard package import, and push the component with the Canvas CLI.

Terminal window

```
npm install date-fns
```

```
import { format } from 'date-fns';
export default function EventDate({ date }) {  return <time>{format(new Date(date), 'PPP')}</time>;}
```

When you run `npx canvas push`, the CLI builds the dependency with the component. The import continues to work when the pushed component is edited in the in-browser code editor.

Use packages that can run in the browser.

## Shared local code with `@/`

[Section titled “Shared local code with @/”](#shared-local-code-with-)

Use `@/` to import shared local code. In a default project, `@/` points to the `src` directory.

```
import { formatDate } from '@/lib/formatDate';
```

## Static asset imports with `./` or `@/`

[Section titled “Static asset imports with ./ or @/”](#static-asset-imports-with--or-)

Use relative imports for static assets that live next to a component.

```
import heroImage from './hero.webp';
export default function Hero() {  return <img src={heroImage} alt="" />;}
```

Static assets can also be imported with `@/`.

```
import introVideo from '@/assets/intro.mp4';
```

Supported static asset types include images, SVG files, audio, video, and font files.

## SVG as a URL

[Section titled “SVG as a URL”](#svg-as-a-url)

Import an SVG without a query string when you need a URL. This works like other static asset imports.

```
import logoUrl from './logo.svg';
export default function LogoImage() {  return <img src={logoUrl} alt="Drupal Canvas" />;}
```

## SVG as a React component with `?react`

[Section titled “SVG as a React component with ?react”](#svg-as-a-react-component-with-react)

Import an SVG with `?react` when you need a React component. This uses SVGR during the build.

```
import LogoIcon from './logo.svg?react';
export default function Logo() {  return <LogoIcon aria-hidden className="size-6" />;}
```

For TypeScript projects, add the SVGR client types to a Vite environment file.

```
/// <reference types="vite/client" />/// <reference types="vite-plugin-svgr/client" />
```

The `?react` form is component code, not a static asset URL. Use plain `.svg` imports when you want Canvas to treat the SVG as a file asset.

## Unsupported imports

[Section titled “Unsupported imports”](#unsupported-imports)

### JavaScript and TypeScript modules inside component directories

[Section titled “JavaScript and TypeScript modules inside component directories”](#javascript-and-typescript-modules-inside-component-directories)

The `@/components` path is for importing other Code Components and component-local static assets. Do not use it to import helper files from inside a component directory.

```
// Do not use this.import { formatPrice } from '@/components/pricing-card/helpers';
```

Move shared helpers to a directory outside `@/components`.

```
import { formatPrice } from '@/lib/formatPrice';
```

### Relative JavaScript and TypeScript modules

[Section titled “Relative JavaScript and TypeScript modules”](#relative-javascript-and-typescript-modules)

Relative imports are supported for static assets, but not for JavaScript and TypeScript modules that should be shared across components.

```
// Do not use this.import { formatDate } from './formatDate';
```

Use an `@/` import instead.

```
import { formatDate } from '@/lib/formatDate';
```

### CSS side-effect imports

[Section titled “CSS side-effect imports”](#css-side-effect-imports)

CSS side-effect imports are not supported in component JavaScript or TypeScript files.

```
// Do not use these.import 'swiper/css';import '@/lib/styles/carousel.css';
```

Put component styles in the component CSS file. Put shared global styles in the project global CSS file.

### Font package imports

[Section titled “Font package imports”](#font-package-imports)

Font package imports are not supported in component JavaScript or TypeScript files.

```
// Do not use this.import '@fontsource/inter';
```

Use [Brand Kit fonts](/canvas/code-components/brand-kit) for fonts that should be available in Canvas.

[Previous  
Local codebase](/canvas/code-components/local-codebase)[Next  
Built-in packages](/canvas/code-components/packages)

**Tool: webfetch**

**Input:**
```json
{
  "url": "https://packagist.org/packages/drupal/ui"
}
```

# [Packagist](/) *The PHP Package Repository*

Toggle navigation

- [Browse](/explore/)

- [About Packagist.org](/about)

- [Submit](/packages/submit)

- [Create account](/register/)

-

  [Sign in](/login/)

  Remember me

  [Use Github](/login/github) Log in

  [No account yet? Create one now!](/register/)

Active filters

Search by [![](/img/sponsors/algolia-logo-light.svg?v=1796040213)](https://www.algolia.com/)

## [drupal /](/packages/drupal/) ui

[![Drupal-Infrastructure](https://www.gravatar.com/avatar/eb46ef1f68b8be083f387a21d24acee774f3160396de2806227e3980ad974ff9?s=40&d=identicon)](/users/Drupal-Infrastructure/ "Drupal-Infrastructure")

Drupal Canvas Code Components library plus editor scaffolding, a home page, and sensible site defaults. Usable on any Canvas site, coupled or decoupled.

##### Package info

[git.drupalcode.org/project/ui.git](https://git.drupalcode.org/project/ui.git "Canonical Repository URL")

[Homepage](https://www.drupal.org/project/ui)

Type:drupal-recipe

pkg:composer/drupal/ui

##### Security

[Advisories](/packages/drupal/ui/advisories): 0

[ Aikido package health analysis](https://intel.aikido.dev/packages/packagist/drupal/ui)

[Transparency log](/transparency-log?package=drupal/ui)

##### Statistics

[Installs](/packages/drupal/ui/stats): 8

[Dependents](/packages/drupal/ui/dependents?order_by=downloads): 0

[Suggesters](/packages/drupal/ui/suggesters): 0

1\.x-dev 2026-05-13 21:26 UTC

Requires

- drupal/canvas: ^1.4

- drupal/canvas\_oauth: ^1

- [drupal/drupal\_cms\_media](/packages/drupal/drupal_cms_media): ^2

- drupal/simple\_oauth: ^6 \|\| ^7

Requires (Dev)

None

Suggests

None

Provides

None

Conflicts

None

Replaces

None

 GPL-2.0-or-later  f4ff4d70c01f8ea87ed5c88de54a1b746c253d23

 Published on Packagist.org on 2026-05-19 21:11 UTC

- [1\.x-dev](#1.x-dev)

This package is auto-updated.

Last update: 2026-11-08 01:21:44 UTC

---

# README

A Drupal recipe that brings the [shadcn/ui](https://ui.shadcn.com) component library to Drupal Canvas. Each shadcn primitive is shipped as a Canvas Code Component — same component API, same Tailwind \+ CSS-variable token contract, same accessibility patterns — but authorable from inside the Canvas page editor and renderable by either Drupal's server-side renderer (coupled) or a Next.js front end (decoupled).

The recipe installs the components, the editor \+ CLI scaffolding to push and validate them, the global CSS asset library that defines the shadcn token contract, and sensible site defaults so a fresh site is ready to build pages immediately.

## What ships

- **Canvas Code Components** (`canvas.js_component.*`) covering layout (Section, Hero, Header, Footer, CTA Banner), content (Card, Heading, Image, Carousel, Testimonial, etc.), navigation (Menu, Breadcrumb, Page Title), base UI (Button, Badge, Alert, Dialog, Tooltip, etc.), and form inputs.

- **Component folder grouping** — Canvas auto-creates a single `"Other"` folder containing all shipped JS components. Editors can reorganize via the editor sidebar (Structure → Canvas → Components). A future Canvas release will let recipes declare a `category` per component so the auto-folder lands items in meaningful groups out of the box; see [.upstream-issues/folder-actionmethod-config-actions.md](.upstream-issues/folder-actionmethod-config-actions.md).

- **Global CSS asset library** (`canvas.asset_library.global`) — the shadcn token contract plus the `.variation-*` classes that drive the colored variations across container components.

- **Canvas takeover of Stark's header and footer regions** — config actions that opt those two regions into Canvas page editing (the main `content` region is handled automatically). Created with `createIfNotExists` so re-applying the recipe doesn't overwrite custom region content. Other Stark regions remain on Drupal's normal block layout.

- **OAuth scope for the Canvas CLI** (`simple_oauth.oauth2_scope.canvas_js_component`) — the scope `@drupal-canvas/cli` uses to authenticate `canvas push`.

- **A demo home page** at `/home` built as a `canvas_page`.

- **A starter logo / favicon** shipped as a file entity (used by the Stark theme — replace with your own brand).

- **Site defaults**: Stark as the public theme, `page.front` set to `/home`, the Linkset endpoint enabled so the Menu component can fetch menus from `/system/menu/{name}/linkset`.

- **Block-disable actions** that hide non-Code-Component blocks from the Canvas UI (does not delete them — just keeps the picker clean).

## Variation system

Each container component (Section, Hero, Header, Footer, Card, CTA Banner, Menu) exposes a `variation` prop with seven values: `primary`, `secondary`, `tertiary`, `accent`, `muted`, `light`, `dark`. The shipped `canvas.asset_library.global` CSS defines `.variation-*` classes that scope-redefine the shadcn token set (`--background`, `--foreground`, `--muted-foreground`) within the component subtree, so nested text, headings, and buttons automatically pick up the variation's contrast colors. No per-component color overrides required.

## Applying

```bash
composer require drupal/ui
drush recipe drupal/recipes/ui
```

Or from another recipe:

```yaml
# my-recipe/recipe.yml
recipes:
  - ui
```

## Requirements

- Drupal ^11

- `drupal/canvas` ^1.4

- `drupal/canvas_oauth` ^1

- `drupal/drupal_cms_media` ^2

- `drupal/simple_oauth` ^6 \|\| ^7

## License

GPL-2.0-or-later.

- [About Packagist.org](/about)

- [Atom/RSS Feeds](/feeds/)

- [Statistics](/statistics)

- [Browse Packages](/explore/)

- [API](/apidoc)

- [Mirrors](/mirrors)

- [Status](https://status.packagist.org/)

- [Dashboard](https://p.datadoghq.com/sb/x98w56x71erzshui-4a54c45f82bacc991e83302548934b6a)

- [](http://github.com/composer/packagist "GitHub")

- [](/contact "Contact")

[![Private Packagist](/img/sponsors/private-packagist.svg?v=1796040213)](https://packagist.com/) provides maintenance and hosting

[![Bunny.net](/img/sponsors/bunny-net.svg?v=1796040213)](https://bunny.net/) provides bandwidth and CDN

[![Aikido](/img/sponsors/aikido.svg?v=1796040213)](https://www.aikido.dev/) provides malware detection

[Sponsor Packagist & Composer](/sponsor/)

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/themes/custom/woldtwerk_lit/package.json"
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/themes/custom/woldtwerk_lit/package.json, lines 1-11
1: {
2:   "name": "@workspace/woldtwerk_lit",
3:   "private": true,
4:   "type": "module",
5:   "devDependencies": {
6:     "class-variance-authority": "0.7.1",
7:     "clsx": "2.1.1",
8:     "lit": "^3.3.3",
9:     "tailwind-merge": "3.5.0"
10:   }
11: }

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/asset_pipeline/package.json"
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/asset_pipeline/package.json, lines 1-8
1: {
2:   "name": "@workspace/asset_pipeline",
3:   "private": true,
4:   "type": "module",
5:   "dependencies": {
6:     "esbuild": "catalog:"
7:   }
8: }

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/package.json"
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/package.json, lines 1-5
1: {
2:   "name": "@workspace/sdc_islands",
3:   "private": true,
4:   "type": "module"
5: }

---

## Assistant

_Thinking:_

Interesting. Should have official local codebase and built-in packages for cva clsx tailwind-merge radix? I'll fetch packages and local. Also drupal/ui project page to assess maturity, perhaps recipe dev only, 8 installs. I should not blindly recommend install especially user asks could. Could respond yes with adaptation due Preact compat, local code needed, no CSS side effects, Tailwind not built-in? Should find docs Tailwind support. Fetch packages and local and perhaps component metadata.

**Tool: webfetch**

**Input:**
```json
{
  "url": "https://project.pages.drupalcode.org/canvas/code-components/local-codebase"
}
```

[Skip to content](#_top)

[Drupal Canvas](/canvas)

CtrlK

Cancel

[GitLab](https://git.drupalcode.org/project/canvas/)[Slack](https://drupal.slack.com/archives/C072JMEPUS1)[drupal.org](https://www.drupal.org/project/canvas)

Select themeDarkLightAuto

Menu

-

  Code Components

  - [Introduction](/canvas/code-components)

  - [Concepts](/canvas/code-components/concepts)

  - [Local codebase](/canvas/code-components/local-codebase)

  - [Imports and assets](/canvas/code-components/imports-and-assets)

  - [Built-in packages](/canvas/code-components/packages)

  - [Data fetching](/canvas/code-components/data-fetching)

  - [Date formatting](/canvas/code-components/date-formatting)

  - [Interface translation](/canvas/code-components/interface-translation)

  - [Responsive images](/canvas/code-components/responsive-images)

  - [Brand Kit](/canvas/code-components/brand-kit)

  - [Component metadata](/canvas/code-components/component-metadata)

  -

    Workbench

    - [Introduction](/canvas/code-components/workbench)

    - [Mocks](/canvas/code-components/workbench/mocks)

    - [Pages](/canvas/code-components/workbench/pages)

    - [Content templates](/canvas/code-components/workbench/content-templates)

    - [Global regions](/canvas/code-components/workbench/regions)

-

  Headless

  - [Introduction](/canvas/headless)

  - [Setup](/canvas/headless/setup)

  - [Multilingual sites](/canvas/headless/multilingual-sites)

  - [Interface translation](/canvas/headless/interface-translation)

  - [Managing component changes](/canvas/headless/managing-component-changes)

  - [FAQ](/canvas/headless/faq)

-

  SDC components

  - [Introduction](/canvas/sdc-components)

  - [Props](/canvas/sdc-components/props)

  - [Slots](/canvas/sdc-components/slots)

  - [Image](/canvas/sdc-components/image)

  - [Validations](/canvas/sdc-components/validations)

  - [Troubleshooting](/canvas/sdc-components/troubleshooting)

-

  AI assistant

  - [Introduction](/canvas/ai-assistant)

-

  Guides

  - [Introduction](/canvas/guides)

  - [Translations](/canvas/guides/translations)

  - [Exposed slots](/canvas/guides/exposed-slots)

-

  APIs

  - [Introduction](/canvas/apis)

  - [Customizing forms](/canvas/apis/customizing-forms)

  - [Theme settings](/canvas/apis/theme-settings)

- [Contributed modules](/canvas/contributed-modules)

[GitLab](https://git.drupalcode.org/project/canvas/)[Slack](https://drupal.slack.com/archives/C072JMEPUS1)[drupal.org](https://www.drupal.org/project/canvas)

Select themeDarkLightAuto

On this page

## On this page

- [Overview](#_top)

- [Start a local codebase](#start-a-local-codebase)

- [Configure a local codebase](#configure-a-local-codebase)

- [Pull from Canvas](#pull-from-canvas)

- [Push to Canvas](#push-to-canvas)

- [JavaScript tooling](#javascript-tooling)

- [Agentic skills](#agentic-skills)

# Code Components \- Local codebase

The Canvas CLI is the command-line tool for working with local Canvas content. Use it when you want to manage Code Components with your own editor, source control, shared local code, static assets, SVGs, package dependencies, or component metadata files. It can also manage pages, content templates, global regions, and Brand Kit fonts.

The most important commands are `push` and `pull`.

[](https://www.npmjs.com/package/@drupal-canvas/cli)

See @drupal-canvas/cli on npm

## Start a local codebase

[Section titled “Start a local codebase”](#start-a-local-codebase)

The fastest way to start a local codebase is with [`@drupal-canvas/create`](https://www.npmjs.com/package/@drupal-canvas/create).

Terminal window

```
npx @drupal-canvas/create@latest
```

Depending on the template, the generated project is generally ready to use with the Canvas CLI. The CLI supports the same component and package imports as the in-browser code editor, and also lets local codebases add shared files, static assets, SVG files, package dependencies, and local `component.yml` metadata.

## Configure a local codebase

[Section titled “Configure a local codebase”](#configure-a-local-codebase)

Use `canvas.config.json` in the project root when your local codebase does not use the default Canvas paths. You can set only the options you need.

```
{  "componentDir": "src/code-components",  "pagesDir": "pages",  "contentTemplatesDir": "content-templates",  "regionsDir": "regions",  "layoutPath": "src/layout.jsx",  "aliasBaseDir": "src",  "outputDir": "dist",  "globalCssPath": "src/global.css",  "sync": {    "pages": true,    "contentTemplates": true,    "regions": true  }}
```

| Option | Default | Purpose |
| --- | --- | --- |
| `componentDir` | `src/components` | Directory scanned for Code Components. The directory can have any name, but must be inside `aliasBaseDir`. |
| `pagesDir` | `pages` | Directory scanned for page definitions. |
| `contentTemplatesDir` | `content-templates` | Directory scanned for content template definitions. |
| `regionsDir` | `regions` | Directory scanned for global region definitions. |
| `layoutPath` | `src/layout.jsx` | Layout component used by Workbench to wrap page and content template previews so global regions render around them. The CLI does not use this option. |
| `aliasBaseDir` | `src` | Base directory for shared local imports that use `@/`. |
| `outputDir` | `dist` | CLI build output directory. Workbench does not use this option. |
| `globalCssPath` | `src/global.css` | Global CSS entry used by the CLI and Workbench. |
| `sync.pages` | `true` | Include pages in `canvas pull` and `canvas push`. Set to `false` to exclude pages by default. |
| `sync.contentTemplates` | `true` | Include content templates in `canvas pull` and `canvas push`. Set to `false` to exclude content templates by default. |
| `sync.regions` | `true` | Include global regions in `canvas pull` and `canvas push`. Set to `false` to exclude global regions by default. |

For existing projects, if `globalCssPath` is not set and `src/global.css` is missing, Canvas temporarily falls back to `src/components/global.css` when that file exists. Move the file to `src/global.css`, or set `globalCssPath` explicitly to keep the legacy location.

The `componentDir` option controls where local tools discover Code Components. The directory can have any name, but it must be inside `aliasBaseDir`. Place each component directly inside `componentDir` instead of nesting component folders inside grouping folders.

```
import Card from '@/components/card';
```

The `aliasBaseDir` option controls shared local code imports. With the default `aliasBaseDir` of `src`, this import resolves from `src/lib/formatDate`.

```
import { formatDate } from '@/lib/formatDate';
```

## Pull from Canvas

[Section titled “Pull from Canvas”](#pull-from-canvas)

Use `canvas pull` to download Canvas content into a local codebase.

Terminal window

```
npx canvas pull
```

The command pulls Code Components, global CSS, pages, content templates, and global regions from Canvas by default. To exclude pages, content templates, or global regions by default, set `sync.pages`, `sync.contentTemplates`, or `sync.regions` to `false` in `canvas.config.json`. To exclude them for a single run, use `--no-pages`, `--no-content-templates`, or `--no-regions`.

Brand Kit fonts are included with `--include-brand-kit` or `CANVAS_INCLUDE_BRAND_KIT=true`. When Brand Kit sync is enabled, the command updates `canvas.brand-kit.json` and downloads font files into the local codebase. See [Brand Kit](/canvas/code-components/brand-kit).

## Push to Canvas

[Section titled “Push to Canvas”](#push-to-canvas)

Use `canvas push` to build and upload local Canvas content.

Terminal window

```
npx canvas push
```

The command discovers components in the local codebase, builds the browser assets, runs the Tailwind CSS build, uploads component configuration, syncs global CSS, and pushes pages, content templates, and global regions by default. To exclude pages, content templates, or global regions by default, set `sync.pages`, `sync.contentTemplates`, or `sync.regions` to `false` in `canvas.config.json`. To exclude them for a single run, use `--no-pages`, `--no-content-templates`, or `--no-regions`.

Brand Kit fonts are included with `--include-brand-kit` or `CANVAS_INCLUDE_BRAND_KIT=true` when `canvas.brand-kit.json` is present.

After Code Components are pushed, they can still be opened and edited in the in-browser code editor. New source files, static assets, SVGs, and package dependencies should continue to be added from the local codebase.

## JavaScript tooling

[Section titled “JavaScript tooling”](#javascript-tooling)

These packages are commonly included in templates scaffolded with `@drupal-canvas/create` and support local Code Component development.

| Package | Description |
| --- | --- |
| [`@drupal-canvas/workbench`](https://www.npmjs.com/package/@drupal-canvas/workbench) | Local preview and development app for Code Components. See [Workbench](/canvas/code-components/workbench). |
| [`@drupal-canvas/eslint-config`](https://www.npmjs.com/package/@drupal-canvas/eslint-config) | ESLint config for validating Code Components. |

## Agentic skills

[Section titled “Agentic skills”](#agentic-skills)

The [`drupal-canvas/skills`](https://github.com/drupal-canvas/skills) repository publishes skills for AI coding agents developing Code Components.

Terminal window

```
npx skills add drupal-canvas/skills
```

[Previous  
Concepts](/canvas/code-components/concepts)[Next  
Imports and assets](/canvas/code-components/imports-and-assets)

**Tool: webfetch**

**Input:**
```json
{
  "url": "https://project.pages.drupalcode.org/canvas/code-components/packages"
}
```

[Skip to content](#_top)

[Drupal Canvas](/canvas)

CtrlK

Cancel

[GitLab](https://git.drupalcode.org/project/canvas/)[Slack](https://drupal.slack.com/archives/C072JMEPUS1)[drupal.org](https://www.drupal.org/project/canvas)

Select themeDarkLightAuto

Menu

-

  Code Components

  - [Introduction](/canvas/code-components)

  - [Concepts](/canvas/code-components/concepts)

  - [Local codebase](/canvas/code-components/local-codebase)

  - [Imports and assets](/canvas/code-components/imports-and-assets)

  - [Built-in packages](/canvas/code-components/packages)

  - [Data fetching](/canvas/code-components/data-fetching)

  - [Date formatting](/canvas/code-components/date-formatting)

  - [Interface translation](/canvas/code-components/interface-translation)

  - [Responsive images](/canvas/code-components/responsive-images)

  - [Brand Kit](/canvas/code-components/brand-kit)

  - [Component metadata](/canvas/code-components/component-metadata)

  -

    Workbench

    - [Introduction](/canvas/code-components/workbench)

    - [Mocks](/canvas/code-components/workbench/mocks)

    - [Pages](/canvas/code-components/workbench/pages)

    - [Content templates](/canvas/code-components/workbench/content-templates)

    - [Global regions](/canvas/code-components/workbench/regions)

-

  Headless

  - [Introduction](/canvas/headless)

  - [Setup](/canvas/headless/setup)

  - [Multilingual sites](/canvas/headless/multilingual-sites)

  - [Interface translation](/canvas/headless/interface-translation)

  - [Managing component changes](/canvas/headless/managing-component-changes)

  - [FAQ](/canvas/headless/faq)

-

  SDC components

  - [Introduction](/canvas/sdc-components)

  - [Props](/canvas/sdc-components/props)

  - [Slots](/canvas/sdc-components/slots)

  - [Image](/canvas/sdc-components/image)

  - [Validations](/canvas/sdc-components/validations)

  - [Troubleshooting](/canvas/sdc-components/troubleshooting)

-

  AI assistant

  - [Introduction](/canvas/ai-assistant)

-

  Guides

  - [Introduction](/canvas/guides)

  - [Translations](/canvas/guides/translations)

  - [Exposed slots](/canvas/guides/exposed-slots)

-

  APIs

  - [Introduction](/canvas/apis)

  - [Customizing forms](/canvas/apis/customizing-forms)

  - [Theme settings](/canvas/apis/theme-settings)

- [Contributed modules](/canvas/contributed-modules)

[GitLab](https://git.drupalcode.org/project/canvas/)[Slack](https://drupal.slack.com/archives/C072JMEPUS1)[drupal.org](https://www.drupal.org/project/canvas)

Select themeDarkLightAuto

On this page

## On this page

- [Overview](#_top)

- [Built-in custom packages](#built-in-custom-packages)

  - [drupal-canvas](#drupal-canvas)

- [Bundled npm packages](#bundled-npm-packages)

  - [Tailwind](#tailwind)

  - [clsx](#clsx)

  - [class-variance-authority](#class-variance-authority)

  - [@drupal-api-client/json-api-client and drupal-jsonapi-params](#drupal-api-clientjson-api-client-and-drupal-jsonapi-params)

  - [swr](#swr)

  - [@tailwindcss/typography](#tailwindcsstypography)

  - [tailwind-merge](#tailwind-merge)

# Code Components \- Built-in packages

## Built-in custom packages

[Section titled “Built-in custom packages”](#built-in-custom-packages)

### drupal-canvas

[Section titled “drupal-canvas”](#drupal-canvas)

The [drupal-canvas](https://www.npmjs.com/package/drupal-canvas) package provides utilities and base components for building Code Components.

#### FormattedText

[Section titled “FormattedText”](#formattedtext)

[](https://git.drupalcode.org/project/canvas/-/blob/1.x/packages/drupal-canvas/src/FormattedText.tsx)

Source Code

A built-in component to render text with trusted HTML using [`dangerouslySetInnerHTML`](https://react.dev/reference/react-dom/components/common#dangerously-setting-the-inner-html).

The content is safe when processed through Drupal’s filter system that is [correctly configured](https://www.drupal.org/docs/administering-a-drupal-site/security-in-drupal/configuring-text-formats-aka-input-formats-for-security).

```
import { FormattedText } from 'drupal-canvas';
export default function Example() {  return (    <FormattedText>      <em>Hello, world!</em>    </FormattedText>  );}
```

#### cn

[Section titled “cn”](#cn)

[](https://git.drupalcode.org/project/canvas/-/blob/1.x/packages/drupal-canvas/src/utils.ts)

Source Code

Utility for combining Tailwind CSS classes.

```
import { cn } from 'drupal-canvas';
export default function Example() {  return <ControlDots className="top-4 left-4 stroke-white absolute" />;}
const ControlDots = ({ className }) => (  <svg    xmlns="http://www.w3.org/2000/svg"    viewBox="0 0 31 9"    fill="none"    strokeWidth="2"    className={cn('w-12', className)}  >    <ellipse cx="4.13" cy="4.97" rx="3.13" ry="2.97" />    <ellipse cx="15.16" cy="4.97" rx="3.13" ry="2.97" />    <ellipse cx="26.19" cy="4.97" rx="3.13" ry="2.97" />  </svg>);
```

#### Utilities for working with JSON:API

[Section titled “Utilities for working with JSON:API”](#utilities-for-working-with-jsonapi)

[](/canvas/code-components/data-fetching)

See data fetching

## Bundled npm packages

[Section titled “Bundled npm packages”](#bundled-npm-packages)

### Tailwind

[Section titled “Tailwind”](#tailwind)

[](https://tailwindcss.com)

tailwindcss.com

Tailwind 4 is available to all components by default. The global CSS is added to all pages with the `@import "tailwindcss"` directive included.

You can use the [`@theme` directive to customize theme variables](https://tailwindcss.com/docs/theme). For example, you can add a new color to your project by defining a theme variable like `--color-drupal-blue`:

```
@theme {  --color-drupal-blue: #009cde;}
```

Now you can use utility classes like `bg-drupal-blue`, `text-drupal-blue`, or `fill-drupal-blue` in your component markup:

```
export default function Example() {  return <div className="bg-drupal-blue">Drupal Blue</div>;}
```

### clsx

[Section titled “clsx”](#clsx)

[](https://github.com/lukeed/clsx)

GitHub Project Page

A tiny utility for constructing `className` strings conditionally. Also serves as a faster & smaller drop-in replacement for the `classnames` module.

```
import { clsx } from 'clsx'
export default function Example() {  return (    <div className={clsx('foo', true && 'bar', 'baz');} />    // => 'foo bar baz'  );};
```

### class-variance-authority

[Section titled “class-variance-authority”](#class-variance-authority)

[](https://github.com/joe-bell/cva)

GitHub Project Page

CVA helps you define components with multiple visual variants (like size, color, state) in a clean, type-safe way. Instead of manually concatenating CSS classes or writing complex conditional logic, you define variants upfront and let CVA handle the class composition.

```
import { cva } from 'class-variance-authority';
const button = cva(  'font-semibold border rounded', // base classes  {    variants: {      intent: {        primary: 'bg-blue-500 text-white border-blue-500',        secondary: 'bg-gray-200 text-gray-900 border-gray-200',      },      size: {        small: 'text-sm py-1 px-2',        medium: 'text-base py-2 px-4',      },    },    defaultVariants: {      intent: 'primary',      size: 'medium',    },  },);
// Usagebutton({ intent: 'secondary', size: 'small' });// Returns: "font-semibold border rounded bg-gray-200 text-gray-900 border-gray-200 text-sm py-1 px-2"
```

### @drupal-api-client/json-api-client and drupal-jsonapi-params

[Section titled “@drupal-api-client/json-api-client and drupal-jsonapi-params”](#drupal-api-clientjson-api-client-and-drupal-jsonapi-params)

[](/canvas/code-components/data-fetching)

See data fetching

### swr

[Section titled “swr”](#swr)

[](/canvas/code-components/data-fetching)

See data fetching

### @tailwindcss/typography

[Section titled “@tailwindcss/typography”](#tailwindcsstypography)

[](https://github.com/tailwindlabs/tailwindcss-typography)

GitHub Project Page

The [@tailwindcss/typography](https://tailwindcss.com/docs/typography-plugin) plugin adds a set of `prose` classes that apply beautiful typographic defaults to vanilla HTML — perfect for rendering rich text from Drupal’s text fields using the `FormattedText` component.

To enable the plugin, add the `@plugin` directive to your **Global CSS**:

```
@plugin "@tailwindcss/typography";
```

Then use the `prose` class on a `FormattedText` component to style the rendered HTML content:

```
import { FormattedText } from 'drupal-canvas';
export default function Article({ body }) {  return (    <FormattedText className="prose lg:prose-xl" as="div">      {body}    </FormattedText>  );}
```

#### Size modifiers

[Section titled “Size modifiers”](#size-modifiers)

Control the overall font size of prose content with size modifiers:

- `prose-sm` — Smaller text (14px)

- `prose-base` — Default size (16px)

- `prose-lg` — Larger text (18px)

- `prose-xl` — Extra large (20px)

- `prose-2xl` — Largest (24px)

These can be combined with responsive prefixes:

```
<FormattedText className="prose md:prose-lg lg:prose-xl">  {body}</FormattedText>
```

#### Dark mode

[Section titled “Dark mode”](#dark-mode)

Use `prose-invert` to switch to an inverted color palette for dark backgrounds:

```
<FormattedText className="prose dark:prose-invert">  {body}</FormattedText>
```

#### Element modifiers

[Section titled “Element modifiers”](#element-modifiers)

Override styles for specific HTML elements inside prose content using `prose-{element}:{utility}` modifiers:

See the [Element modifiers documentation](https://github.com/tailwindlabs/tailwindcss-typography?tab=readme-ov-file#element-modifiers) for the full element list and examples.

```
<FormattedText className="prose prose-headings:underline prose-a:text-blue-600 prose-img:rounded-xl">  {body}</FormattedText>
```

#### Undoing prose styles

[Section titled “Undoing prose styles”](#undoing-prose-styles)

Use the `not-prose` class to exclude a block from prose styling:

```
<article className="prose">  <h1>My Heading</h1>  <div className="not-prose">    {/* This content is not affected by prose styles. */}  </div></article>
```

#### Removing the max-width

[Section titled “Removing the max-width”](#removing-the-max-width)

Each prose size includes a built-in `max-width`. Add `max-w-none` to let content fill its container:

```
<FormattedText className="prose max-w-none">  {body}</FormattedText>
```

### tailwind-merge

[Section titled “tailwind-merge”](#tailwind-merge)

[](https://github.com/dcastil/tailwind-merge)

GitHub Project Page

A utility function to efficiently merge Tailwind CSS classes in JS without style conflicts.

```
import { twMerge } from 'tailwind-merge';
twMerge('px-2 py-1 bg-red hover:bg-dark-red', 'p-3 bg-[#B91C1C]');// → 'hover:bg-dark-red p-3 bg-[#B91C1C]'
```

[Previous  
Imports and assets](/canvas/code-components/imports-and-assets)[Next  
Data fetching](/canvas/code-components/data-fetching)

**Tool: webfetch**

**Input:**
```json
{
  "url": "https://www.drupal.org/project/ui"
}
```

[Skip to main content](#content) [Skip to search](#search-block-form)

Can we use first and third party cookies and web beacons to [understand our audience, and to tailor promotions you see](https://www.drupal.org/terms)?  
Yes, pleaseNo, do not track me

[![Main menu](/sites/all/themes/bluecheese/images/icon-w-menu.svg)](#block-system-main-menu)

- [Drupal.org home](/home "Drupal.org home page")

- [Discover Drupal](https://www.drupal.org/about/overview/technical)

  - [Drupal Core](https://www.drupal.org/about/overview/technical "The open source framework behind millions of websites.")

  - [Drupal CMS](https://new.drupal.org/drupal-cms "Drupal CMS puts the power of Drupal into the hands of marketers, designers and content creators.")

  - [Drupal AI](https://new.drupal.org/ai "Open limitless possibilities with Drupal AI")

  - [Case Studies](https://www.drupal.org/case-studies "Powerful stories that show Drupal solutions in the real world.")

  - [Drupal for Government](https://www.drupal.org/industries/government "Drupal is the open-source CMS that enables digital transformation of government and increases citizen engagement.")

  - [Drupal for Higher Education](https://www.drupal.org/industries/education "See why 70% of the world's leading universities chose Drupal.")

  - [Drupal for Nonprofit](https://www.drupal.org/industries/nonprofit "See why Drupal is the open-source CMS choice for some of the world’s most influential nonprofits.")

  - [Drupal for eCommerce](https://www.drupal.org/industries/ecommerce "Natively integrate content and commerce.")

  - [Drupal for FinTech](https://www.drupal.org/industries/fintech "Secure and trustworth FinTech infrastructure.")

  - [Drupal for Healthcare](https://www.drupal.org/industries/healthcare "Drupal powers systems that are secure, patient-centric and engaging.")

  - [Drupal for Enterprise](https://new.drupal.org/industries/enterprise "Why enterprise organizations choose Drupal for multi-brand governance and global scale.")

  - [Drupal for Retail](https://new.drupal.org/industries/retail "See how Drupal delivers retail experiences across every channel and touchpoint.")

  - [Drupal for Travel & Tourism](https://new.drupal.org/industries/travel "Discover how Drupal powers travel across websites, mobile, and onboard experiences.")

- [Build with Drupal](https://www.drupal.org/docs/official_docs/local-development-guide)

  - [Download Drupal](/download "Download Drupal and the extensions you need")

  - [Documentation](/documentation "Full knowledge base including Drupal 7 resources")

  - [Getting started](https://www.drupal.org/docs/getting-started "All documentation")

  - [Local Development Guide](https://www.drupal.org/docs/official_docs/local-development-guide)

  - [Developer Resources](https://www.drupal.org/developers)

  - [Drupal CMS User Guide](https://new.drupal.org/docs/drupal-cms "Drupal CMS User Guide")

  - [Drupal User Guide](https://www.drupal.org/docs/user_guide/en/index.html "Drupal User Guide")

  - [API](https://api.drupal.org/api/drupal/11.x "Drupal API")

  - [Modules](https://www.drupal.org/project/modules "Drupal Modules")

  - [Themes](https://www.drupal.org/project/themes "Drupal themes")

  - [Recipes](https://www.drupal.org/browse/recipes)

  - [Site Templates](https://new.drupal.org/browse/site-templates)

  - [Issue queues](/project/issues "Report issues and contribute improvements")

  - [Security Advisories](/security "Stay on top of the latest security alerts and updates")

- [Partners & Services](https://www.drupal.org/drupal-services)

  - [Find a Drupal Certified Partner](https://www.drupal.org/drupal-services "Connect with the best Drupal agencies around the world.")

  - [Become a Drupal Certified Partner](https://new.drupal.org/association/become-a-drupal-certified-partner "Join an elite network of agencies committed to Drupal excellence and innovation.")

  - [Find a Hosting Provider](https://www.drupal.org/hosting "Find a hosting provider for your Drupal project.")

  - [Find a Migration Partner](https://www.drupal.org/about/drupal-7/d7eol/migration-resource-center/enterprise "Get help with your migration to the latest version of Drupal.")

  - [Find Training](https://www.drupal.org/training "Upskill your Drupal team.")

  - [Drupal Steward](https://www.drupal.org/steward "Ensure your website is protected with Drupal Steward.")

- [Community](https://www.drupal.org/community)

  - [About the Community](https://www.drupal.org/community "Come for the code, stay for the community.")

  - [How to Contribute](https://www.drupal.org/community/contributor-guide "Get involved in growing and evolving Drupal.")

  - [DrupalCon](https://events.drupal.org/ "DrupalCon unites experts from around the globe who create ambitious digital experiences. Network, learn, and be inspired.")

  - [Events](https://www.drupal.org/community/events "Discover local events, community meet-ups, and training.")

  - [News & Blogs](https://www.drupal.org/blog "News and stories about Drupal.")

  - [Forum](https://www.drupal.org/forum "Got a question about Drupal? Find answers on the Drupal forums.")

  - [Slack](/community/contributor-guide/reference-information/talk/tools/slack "Get support and comminicate with the global Drupal community.")

  - [Newsletters](https://www.drupal.org/subscribe "Sign up for Drupal news and manage your subscriptions.")

  - [Drupal Swag Shop](https://www.drupal.org/swag "Get your Drupal branded merch!")

  - [Drupal Advocacy Program](https://new.drupal.org/advocacy "Help the world catch up to what Drupal can do.")

- [Support Drupal](/association "Support the Drupal Association - the non-profit that supports the Drupal project")

  - [The Drupal Association](/association "Meet the non-profit accelerating Drupal innovation")

  - [Donate](/association/donate "Donate to the non-profit that supports Drupal")

  - [Become a Partner](/association/become-a-drupal-certified-partner "Join the network of official Drupal Certified Partners")

  - [Become a Ripple Maker](/association/RippleMakers "Become an individual member of the Drupal Association")

  - [Become a Drupal Sustaining Member](https://www.drupal.org/sustaining-members%20)

  - [Drupal Swag Shop](https://www.drupal.org/swag?utm_source=drupalorg&utm_medium=banner&utm_campaign=drupal_swag_shop_2020_09_17 "Get your Drupal-branded bucket hats, hoodies, and more")

- [Get Started](/try-hosting "Try Drupal")

  - [Try Drupal CMS](https://new.drupal.org/drupal-cms/trial)

  - [Try Hosting](/try-hosting)

[Return to content](#top)

## Search form

Search

- [![Log in, view profile, and more](https://www.drupal.org/sites/all/themes/bluecheese/images/icon-w-user.svg)](#block-system-user-menu)

  - [Log in](/user/login?destination=node/172568)

  - [Create account](/user/register?destination=node/172568)

[![Drupal.org](https://www.drupal.org/sites/all/modules/drupalorg/drupalorg/images/drupal-wordmark-062025.svg)](/ "Drupal.org")

[General projects](/project/project_general)

# UI

## Primary tabs

- [View(active tab)](/project/ui)

- [Version control](/project/ui/git-instructions)

Project to be used for a Drupal recipe. Details forthcoming.

### Project information

- Project categories: [Content editing experience](/project/project_general?f%5B3%5D=im_vid_3%3A57)

- Created by [dmitrig01](/u/dmitrig01) on 2 September 2007, updated 21 August 2026

- ![shield](/sites/all/modules/drupalorg/drupalorg/images/shield-icon-black.svg)Stable releases for this project are covered by the [security advisory policy](/security-advisory-policy).  
There are currently no supported stable releases.

### Releases

- [View all releases](/project/ui/releases)

⋅ Categories: [Content editing experience](/module-categories/content)

## Maintainers

[![thejimbirch's picture](https://www.drupal.org/files/styles/grid-2-2x-square/public/user-pictures/picture-2507260-1760107948.jpg?itok=To25kMOc "thejimbirch's picture")](/u/thejimbirch "View user profile.")

[thejimbirch](/u/thejimbirch)

## Resources

-

  [Read license](https://www.gnu.org/licenses/old-licenses/gpl-2.0.html)

- [Projects that extend this](/project/ui/ecosystem)

## Development

- [Source code](https://git.drupalcode.org/project/ui)

- [Issues](https://git.drupalcode.org/project/ui/-/work_items)

- [Commit log](https://git.drupalcode.org/project/ui/-/commits)

- [GitLab activity](https://git.drupalcode.org/project/ui/activity)

- [Report a security vulnerability](https://git.drupalcode.org/project/ui/-/work_items/new?issue%5Bconfidential%5D=true&issue%5Bdescription%5D=Keep%20%E2%80%9CTurn%20on%20confidentiality%E2%80%9D%20checked%20to%20report%20a%20potential%20security%20issue.%0A%0AThis%20module%20has%20a%20%7Binsert%20type%7D%20vulnerability.%0A%0AYou%20can%20see%20this%20vulnerability%20by%3A%0A1.%20Enabling%20the%20module%0A2.%20As%20a%20user%20with%20%7Bpermission%20name%7D%20permission%20do%20%7Bsome%20step%7D%0A3.%20%7Blist%20more%20steps%20as%20necessary%7D)

- [View change records](/list-changes/ui)

#### News items

- [News](https://www.drupal.org/news)

- [Planet Drupal](https://www.drupal.org/planet "News from Drupal community members")

- [Social media](https://www.drupal.org/about/media-kit/social-media "Drupal on social media")

- [Sign up for Drupal news](https://www.drupal.org/subscribe)

- [Security advisories](https://www.drupal.org/security "Announcements from the Drupal Security Team")

#### Our community

- [Community](https://www.drupal.org/community)

- [Services](https://www.drupal.org/drupal-services "People and organizations offering Drupal services"), [Training](https://www.drupal.org/training "People and organizations offering Drupal training") & [Hosting](https://www.drupal.org/hosting "Organizations offering Drupal hosting")

- [Contributor guide](https://www.drupal.org/community/contributor-guide)

- [Groups & meetups](https://groups.drupal.org/groups "groups.drupal.org")

- [DrupalCon](https://events.drupal.org "Upcoming and past DrupalCons")

- [Code of conduct](https://www.drupal.org/dcoc "Drupal code of conduct")

#### Documentation

- [Documentation](https://www.drupal.org/documentation "Documentation for working with Drupal")

- [Drupal Guide](https://www.drupal.org/docs)

- [Drupal User Guide](https://www.drupal.org/docs/user_guide/en/index.html)

- [Developer docs](https://www.drupal.org/documentation/develop)

- [API.Drupal.org](https://api.drupal.org/ "Drupal API reference")

#### Drupal code base

- [Download & Extend](https://www.drupal.org/download)

- [Drupal core](https://www.drupal.org/project/drupal "Download the latest version of the Drupal software")

- [Modules](https://www.drupal.org/project/project_module "Download add-on features and functionality")

- [Themes](https://www.drupal.org/project/project_theme "Download pre-designed styles for Drupal")

- [Distributions](https://www.drupal.org/project/project_distribution "Download a pre-packaged Drupal site")

#### Governance of community

- [About](https://www.drupal.org/about)

- [Web accessibility](https://www.drupal.org/about/features/accessibility "Our committment to accessibility")

- [Drupal Association](https://www.drupal.org/association "About the Drupal Association")

- [About Drupal.org](https://www.drupal.org/drupalorg "About Drupal.org")

- [Terms of service](https://www.drupal.org/terms "Drupal.org terms of service")

- [Privacy policy](https://www.drupal.org/privacy "Drupal.org privacy policy")

Drupal is a [registered trademark](/about/trademark) of [Dries Buytaert](https://dri.es).

**Tool: webfetch**

**Input:**
```json
{
  "url": "https://project.pages.drupalcode.org/canvas/code-components/concepts"
}
```

[Skip to content](#_top)

[Drupal Canvas](/canvas)

CtrlK

Cancel

[GitLab](https://git.drupalcode.org/project/canvas/)[Slack](https://drupal.slack.com/archives/C072JMEPUS1)[drupal.org](https://www.drupal.org/project/canvas)

Select themeDarkLightAuto

Menu

-

  Code Components

  - [Introduction](/canvas/code-components)

  - [Concepts](/canvas/code-components/concepts)

  - [Local codebase](/canvas/code-components/local-codebase)

  - [Imports and assets](/canvas/code-components/imports-and-assets)

  - [Built-in packages](/canvas/code-components/packages)

  - [Data fetching](/canvas/code-components/data-fetching)

  - [Date formatting](/canvas/code-components/date-formatting)

  - [Interface translation](/canvas/code-components/interface-translation)

  - [Responsive images](/canvas/code-components/responsive-images)

  - [Brand Kit](/canvas/code-components/brand-kit)

  - [Component metadata](/canvas/code-components/component-metadata)

  -

    Workbench

    - [Introduction](/canvas/code-components/workbench)

    - [Mocks](/canvas/code-components/workbench/mocks)

    - [Pages](/canvas/code-components/workbench/pages)

    - [Content templates](/canvas/code-components/workbench/content-templates)

    - [Global regions](/canvas/code-components/workbench/regions)

-

  Headless

  - [Introduction](/canvas/headless)

  - [Setup](/canvas/headless/setup)

  - [Multilingual sites](/canvas/headless/multilingual-sites)

  - [Interface translation](/canvas/headless/interface-translation)

  - [Managing component changes](/canvas/headless/managing-component-changes)

  - [FAQ](/canvas/headless/faq)

-

  SDC components

  - [Introduction](/canvas/sdc-components)

  - [Props](/canvas/sdc-components/props)

  - [Slots](/canvas/sdc-components/slots)

  - [Image](/canvas/sdc-components/image)

  - [Validations](/canvas/sdc-components/validations)

  - [Troubleshooting](/canvas/sdc-components/troubleshooting)

-

  AI assistant

  - [Introduction](/canvas/ai-assistant)

-

  Guides

  - [Introduction](/canvas/guides)

  - [Translations](/canvas/guides/translations)

  - [Exposed slots](/canvas/guides/exposed-slots)

-

  APIs

  - [Introduction](/canvas/apis)

  - [Customizing forms](/canvas/apis/customizing-forms)

  - [Theme settings](/canvas/apis/theme-settings)

- [Contributed modules](/canvas/contributed-modules)

[GitLab](https://git.drupalcode.org/project/canvas/)[Slack](https://drupal.slack.com/archives/C072JMEPUS1)[drupal.org](https://www.drupal.org/project/canvas)

Select themeDarkLightAuto

On this page

## On this page

- [Overview](#_top)

- [Props](#props)

- [Slots](#slots)

# Code Components \- Concepts

Code Components use props and slots to define how they receive data and how other components can be placed inside them.

Props and slots can be managed in the Canvas UI. When you work with a local codebase, the same definitions live in [component metadata](/canvas/code-components/component-metadata).

## Props

[Section titled “Props”](#props)

Props allow the component to define inputs when an instance of it is used on a page. Each prop can specify its type, whether it is required, and provide an example value.

In the Canvas UI, prop definitions appear in the Component Data pane.

![A form showing the Props tab of the Component Data pane in Drupal’s Experience
Builder. The form has two examples showing fields for the Prop name, Type,
Required, and an Example value](/canvas/_astro/props.BsgyAY4b_86fkk.webp)

In a local codebase, prop definitions live in `component.yml` under `props`. See [prop metadata](/canvas/code-components/component-metadata#prop-metadata) for the supported schema types.

Props are automatically converted to camelCase when passed as parameters to the Code Component.

```
const Hello = ({ firstName }) => {  return <div className="text-3xl">Hello, {firstName}!</div>;};
export default Hello;
```

## Slots

[Section titled “Slots”](#slots)

Slots allow you to place other Code Components, or any other Drupal Canvas provided component, inside your component.

In the Canvas UI, slot definitions also appear in the Component Data pane.

![A form showing the Slots tab of the Component Data pane in Drupal’s Experience
Builder. The form has an example showing slots named “Header” and “Button
Footer” with Example HTML/JSX values of a simple div element containing text](/canvas/_astro/props.BsgyAY4b_86fkk.webp)

In a local codebase, slot definitions live in `component.yml` under `slots`. See [slot metadata](/canvas/code-components/component-metadata#slot-metadata) for the local metadata shape.

```
const Jumbotron = ({ header, buttonFooter }) => {  return (    <section>      <div>{header}</div>      <div>        <button>          <a href="#">CTA Button</a>        </button>        {buttonFooter}      </div>    </section>  );};
export default Jumbotron;
```

Like props, slot names are camelCased when passed as parameters to the component code.

Once a slot has been added to a component, saved, and added to a page, the slot becomes visible as a place where other components can be added.

In the page-building UI, saved slots appear in the Layers panel and the page preview as places where components can be dropped.

![Drupal’s Drupal Canvas showing a component named Jumbotron in the Layers
panel, with 2 slots visible named “Header” and “Button Footer”. Both slots are
also visible as an outline in the central page preview](/canvas/_astro/slots-2.DsKy65O__1T2xL4.webp)

Components can now be added to the slot by dragging them in from the Library. When a component is added to the slot, you can configure its props in the Settings panel on the right side.

After a component is placed in a slot, Canvas shows the nested component in Layers and lets you configure its props in the Settings panel.

![Drupal’s Drupal Canvas showing the Layers panel which contains a
Jumbotron component and Hello component below it. The preview shows the
rendering of both components, and the Settings section shows a form where a name
can be entered for the Hello component.](/canvas/_astro/slots-3.Bn2vcUgi_167rem.webp)

[Previous  
Introduction](/canvas/code-components)[Next  
Local codebase](/canvas/code-components/local-codebase)

**Tool: websearch**

**Input:**
```json
{
  "query": "site:project.pages.drupalcode.org/canvas Tailwind code components Canvas CSS"
}
```

## [Contributed modules](https://project.pages.drupalcode.org/canvas/contributed-modules)

- [Canvas Studio Tailwind](https://www.drupal.org/project/canvas_studio_tailwind): Tailwind CSS mappings and components for Canvas Studio.

build, set of design tokens, and stylesheet between a

## [Code Components - Built-in packages](https://project.pages.drupalcode.org/canvas/code-components/packages)

Utility for combining Tailwind CSS classes.
```
import { cn } from ' drupal-canvas ' ; export default function Example ()

## [Code Components - Workbench](https://project.pages.drupalcode.org/canvas/code-components/workbench)

| `globalCssPath` | `"src/global.css"` | Global CSS entrypoint loaded into the preview iframe. This is where Workbench picks up shared styles and Tailwind setup. |

## [Code Components](https://project.pages.drupalcode.org/canvas/code-components)

Code Components contain your own JavaScript and CSS and they can be managed in the Canvas UI. They can be reused and incorporate dynamic elements such as page data, custom input data, and third-party

## [APIs - Import maps](https://project.pages.drupalcode.org/canvas/apis/import-maps)

### Adding a Tailwind CSS plugin
Section titled “Adding a Tailwind CSS plugin”
To make a Tailwind CSS plugin available for use with the `@plugin` directive in Global CSS, add it to the import map.

## [Code Components - Imports and assets](https://project.pages.drupalcode.org/canvas/code-components/imports-and-assets)

The in-browser code editor is for editing component files that already exist in Canvas. It can use imports whose targets are already available, including imports that were pushed from a local

## [Build Canvas Pages with AI Chatbot](https://project.pages.drupalcode.org/canvas/ai-assistant)

an integrated AI chatbot that streamlines the creation of Canvas pages. This powerful tool allows you to either **generate new Code Components or leverage existing components to create content**.

## [Code Components - Local codebase](https://project.pages.drupalcode.org/canvas/code-components/local-codebase)

own editor, source control, shared local code, static assets, SVGs, package dependencies, or component metadata files. It can also manage pages, content templates, global regions, and Brand Kit fonts.

## [Code Components - Brand Kit](https://project.pages.drupalcode.org/canvas/code-components/brand-kit)

Components and pages.

Use Brand Kit fonts for fonts that should be available in Canvas. Put component styles in the component CSS file, and put shared global styles in the project global CSS file.

## [Headless - Setup](https://project.pages.drupalcode.org/canvas/headless/setup)

- Your app’s own components in the Canvas component library, and one of them placed on a page.

**Tool: websearch**

**Input:**
```json
{
  "query": "site:git.drupalcode.org/project/ui shadcn Preact Radix Canvas"
}
```

## [Files · 1.5.2 · project / canvas · GitLab](https://git.drupalcode.org/project/canvas/tree/1.5.2)

themes/canvas_stark · ui .adr-dir .cspell.json .env.defaults ... Drupal Canvas enables site builders without Drupal experience to easily theme ...

## [Canvas AI: Add Tools dropdown to chat UI (#3591856) · Issues · project / canvas · GitLab](https://git.drupalcode.org/project/canvas/-/work_items/3591856)

"label": "Page builder", "description": "Builds and edits page layouts." }, { "id": "component_agent", "label": "Component builder", "description": "Creates React/Preact code components."

## [New CLI discovery and build for Code Components (!614) · Merge requests · project / canvas · GitLab](https://git.drupalcode.org/project/canvas/-/merge_requests/614)

- Added typescript support to CLI but we should add it here too for the Canvas code editor [https://www.drupal.org/project/canvas/issues/3562289](https://www.drupal.org/project/canvas/issues/3562289)

## [Create initial version of JS build (1a7329f7) · Commits · project / react_flow · GitLab](https://git.drupalcode.org/project/react_flow/-/commit/1a7329f747d9a0baddfa17f18a3b761e5b4efd17)

Diff line { "$schema": "https://ui.shadcn.com/schema.json", "style": "new-york", "rsc": false, "tsx": true, "tailwind": { "config": "", "css": "src/index.css", "baseColor": "neutral", "cssVariables":

## [3630854: Fix React DOM conflicts in Canvas media widget (!44) · Merge requests · project / media_directories · GitLab](https://git.drupalcode.org/project/media_directories/-/merge_requests/44)

**Summary**
Prevents the Media Directories widget from directly manipulating React-managed DOM elements when used within Drupal Canvas component instance forms.
**Changes**
Avoids direct preview DOM

## [#3591952 Canvas AI: Prevent the selected Tool from changing during a chat turn (!1604) · Merge requests · project / canvas · GitLab](https://git.drupalcode.org/project/canvas/-/merge_requests/1604)

as several POSTs to `/admin/api/canvas/ai-dev` under one `request_id`, and each of them carries the active Tool as `selected_tool`. Two gaps let the Tool change in the middle of a turn:
- The Tools

## [Add `document` object $ref for linking locally hosted documents (#3591885) · Issues · project / canvas · GitLab](https://git.drupalcode.org/project/canvas/-/work_items/3591885)

only applies to remote video. Linking a document has no oEmbed dependency. The shipped `video` shape (`schema.json`, `JsonSchemaObjectRef::Video`, the `Video` arm in

## [Duplicating a page template silently does nothing: the GET representation is no longer a valid POST body (#3592176) · Issues · project / canvas · GitLab](https://git.drupalcode.org/project/canvas/-/work_items/3592176)

## Problem/Motivation The "Duplicate" item in a page template's menu (Templates panel → Page templates) appears to do nothing: no template is created and no error is shown. The request is sent and

## [Hydrate components with diamond dependencies (#3591748) · Issues · project / canvas · GitLab](https://git.drupalcode.org/project/canvas/-/work_items/3591748)

but `$seen` is treated as a **global "already visited" set** that is carried across sibling branches. Because Drupal sorts config dependencies, the top component visits the shared leaf

## [Add "Typed Data browser" internal HTTP API for `content-entity-reference` props' selection UI — single-target-bundle references only (#3585354) · Issues · project / canvas · GitLab](https://git.drupalcode.org/project/canvas/-/work_items/3585354)

configure a JS component's content-entity-reference dependencies, an editor needs to pick a target entity type and bundle and then choose which of its fields the component should bind to. Two pieces

---

## Assistant

_Thinking:_

I now have subagent findings perhaps contradictory to official current Canvas docs: local codebase now supports dependencies including Radix built by CLI. Repo custom sdc_islands_preact integration perhaps Canvas code components SSR via Node sidecar and import map constraints. Should carefully distinguish official Canvas local code component vs repo existing in-browser stored config. User asks "Could we use shadcn with canvas code components?" User may want use shadcn with current system. Should inspect key files myself for accurate response. Read README sections, example config, tailwind, limitations, React readme, perhaps canvas installed version. Use read parallel.

The short answer is **yes for the shadcn styling approach, but not by blindly pasting every stock component**. The main compatibility question is Radix/React versus Canvas’s Preact runtime; I’m checking this repo’s integration before recommending an approach.

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/modules/sdc_islands_preact/README.md",
  "offset": 1,
  "limit": 190
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/modules/sdc_islands_preact/README.md, lines 1-174
1: # SDC islands: Preact
2: 
3: Preact islands for `sdc_islands`: the `preact` IslandRenderer plugin
4: (`NAME.tsx`/`NAME.jsx` next to `component.yml`) and the server rendering of
5: Canvas code components, which are Preact islands too. Both render through
6: Canvas' `#type astro_island`: sdc_islands' generic `Ssr\IslandSsr`
7: (`sdc_islands.island_ssr`) server-renders the island in pre-render callbacks
8: around Canvas' own (sdc_islands' `Hook\SsrHooks::elementInfoAlter()`), and
9: Canvas' Astro client hydrates it instead of rendering it (for most SDC islands
10: its plain Preact client, see [Renderer client](#renderer-client)). The Canvas
11: side of that server render is `PreactRenderer::alterSsrPayload()` and
12: `::processSsrResult()`. Depends on `sdc_islands` and `canvas`.
13: 
14: What lives here:
15: 
16: | Piece                                                        | Purpose                                                                                                                                                                                                                                                                                          |
17: | ------------------------------------------------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------ |
18: | `Plugin\IslandRenderer\PreactRenderer`                       | `#type astro_island` around the component's default export; `libraries()` maps directives to loaders (`load`/`only`: `canvas/astro.hydration`, `idle`/`visible`: `sdc_islands_preact/hydration_directives`)                                                                                      |
19: | `PreactRenderer::alterSsrPayload()`, `Ssr\CodeComponentData` | the Canvas part of the SSR of every Preact `astro_island` (SDC islands and Canvas code components): preview and draft islands stay client-only, the `code_components` setting, `canvasData` of a code component, the SSR-only import map entries; `::processSsrResult()` prints the SWR fallback |
20: | `ImportMap\CanvasImportMap`, `Hook\ImportMapHooks`           | Canvas' global import map merged into sdc_islands' `ImportMap` for Preact islands (`hook_sdc_islands_import_map_alter()`, Canvas' entries win); `@sdc-islands/fetch`, the scoped `swr` wrapper (`hook_canvas_importmap_alter()`); `preact-render-to-string` for SSR only                         |
21: | `Hook\SettingsHooks`, `EventSubscriber\SettingsSubscriber`   | `sdc_islands_preact.settings:code_components` on sdc_islands' settings form and status report; invalidates rendered output when it changes                                                                                                                                                       |
22: | `Render\RendererClient`, `Hook\ElementInfoHooks`             | an `astro_island` pre-render callback between `IslandSsr::postRender()` and `IslandModules`: gives SDC islands Canvas' plain Preact client (see [Renderer client](#renderer-client))                                                                                                             |
23: | `Hook\AssetPipelineHooks`                                    | `js/fetch.ts`, `js/swr.ts` as build entries                                                                                                                                                                                                                                                      |
24: | `ssr/renderers/preact.mjs`                                   | the server renderer (Astro's Preact renderer contract, SWR fallback, fetch replay through sdc_islands' `ssr/fetch-scope.mjs`)                                                                                                                                                                    |
25: | library `hydration_directives`                               | the `idle`/`visible` Astro loaders Canvas' bundle does not ship: an alias of sdc_islands' `astro_directives` (`js/astro-directives.ts`), shared by every `astro_island` renderer                                                                                                                 |
26: | `js/fetch.ts`, `js/swr.ts`                                   | `useFetch()` (`@sdc-islands/fetch`) and the `swr` wrapper that reads the server's fallback data                                                                                                                                                                                                  |
27: | library `preact_signals`                                     | `@preact/signals`, vendored from this module's `node_modules`, bound to Canvas' Preact                                                                                                                                                                                                           |
28: 
29: ## Client directives
30: 
31: A Preact island uses Astro's directive syntax. `client:load`, `client:idle`, `client:visible` and `client:only` mean what they mean in an `.astro` file: `load` hydrates as soon as the island's module arrives, `idle` when the browser is idle, `visible` when the island scrolls into view, and `only` skips server rendering and renders in the browser. **No directive means HTML only**, which is Astro's default for a component outside an island: the component is server-rendered, the island is flattened to that markup, and the page ships neither the island runtime nor an import map for it. How to set a directive (placement or `component.yml` default) is described in sdc_islands' README.
32: 
33: - `client:media` is not supported: Astro reads a media query from the directive options, and Canvas uses `opts.value` for the framework name, so there is nowhere to put the query. `rootMargin` (visible) and `timeout` (idle) are not configurable for the same reason; both use Astro's defaults.
34: - The `idle` and `visible` loaders come from sdc_islands' `js/astro-directives.ts` (library `sdc_islands/astro_directives`), because Canvas' Astro bundle only ships `only` and `load`. They import the scheduling that all renderers share as `@sdc-islands/directives` (sdc_islands' `js/directives.ts`).
35: 
36: ### Renderer client
37: 
38: Canvas sets every island's renderer to `canvas-client.js`, which wraps the component in `drupal-canvas`' providers and so loads the whole `drupal-canvas` runtime (about 40 KB gzip). An SDC island is server-rendered without those providers, so when its static imports reach neither `drupal-canvas` nor `drupal-canvas/react` and it has no `hydration-data` attribute, `Render\RendererClient` switches it to the plain Astro Preact client Canvas ships next to it (`dist/client.js`). Canvas code components, preview islands and islands with another renderer keep theirs.
39: 
40: ### Canvas code components
41: 
42: Canvas' `astro_island` element gets a server-render step before and after Canvas' own processing. Canvas' client then hydrates instead of rendering.
43: 
44: Pros:
45: 
46: - **SSR for editor-made components without changing Canvas.** The editor preview is left alone (preview islands stay client-only).
47: - **Same context as in the browser.** The sidecar gets the `canvasData` Canvas attaches for the component's declared data dependencies, so `usePageContext()` and `useSiteContext()` render on the server.
48: 
49: Cons:
50: 
51: - **Relies on Canvas internals:** the island's template variables, Astro's `client` attribute behavior, the exports of Canvas' `swr` build and the `dataDependencies` format. A Canvas update can break it. Missing internals make it fall back to client-only rendering instead of failing.
52: - **Not every component can render on the server.** Code that touches `window` or `document` while rendering falls back to the browser.
53: 
54: ### Data fetching with the visitor's access rights
55: 
56: `useJsonApiClient()` + `useSWR` (the Canvas docs pattern) or `useFetch()`:
57: 
58: 1. The sidecar records the requests; JSON:API always, plain same-origin GET/HEAD below `fetch_prefixes`.
59: 2. Drupal fetches them as internal sub-requests in the visitor's session.
60: 3. The sidecar renders again with the results as SWR fallback data, which is also embedded for hydration.
61: 
62: Pros:
63: 
64: - **Correct permissions.** Entity, field and query access apply exactly as for the visitor (verified: admin sees the unpublished page, anonymous doesn't).
65: - **Correct caching.** Cache tags and contexts from the prefetched responses bubble into the page; plain requests add the `user` cache context.
66: - **No loading flash.** The page arrives with data, and the browser starts from the same data before SWR revalidates.
67: - **No component changes.** Standard Canvas data fetching code works as documented.
68: 
69: Cons:
70: 
71: - **Latency.** Each island with data costs up to three sidecar calls plus sub-requests on an uncached render.
72: - **Only prefetchable requests are in the HTML.** JSON:API through the provided client, and plain `fetch()` below `fetch_prefixes`; anything else loads in the browser only.
73: - **Plain fetch() is an allow-list, not a general proxy.** Only same-origin GET/HEAD below the configured prefixes are replayed; the policy (`src/Ssr/FetchPolicy.php`) refuses everything else.
74: - **Personalized output caches less.** Per-user data adds cache contexts.
75: - **Data ends up in the HTML source.** Only what the visitor may see, but it is visible in "view source".
76: - **Components must render whenever `data` is set.** With prefetched data SWR still reports `isLoading` during revalidation.
77: - **JSON:API limitations show through.** For entity types without query-access support (like Canvas pages), filtering is admin-only, and other users get an empty list.
78: 
79: ### TypeScript and editor support
80: 
81: `tsconfig.json` maps every Canvas import map name to the types of the package Canvas really ships, pinned to Canvas' lockfile versions.
82: 
83: Pros:
84: 
85: - **Types match the runtime.** For example, `react` is typed as `preact/compat`, at the Preact version Canvas uses.
86: - **Code components get checked too**, via JSDoc in `.jsx`. This caught real bugs: the Canvas docs' linkset example uses fields that don't exist.
87: - **The compiler reads the same config** (including `extends`), so the editor and the output agree.
88: 
89: Cons:
90: 
91: - **Manual upkeep.** Type package versions must follow Canvas updates by hand.
92: - **Upstream type gaps**, e.g. `LinksetMenuItem` lacks `title`.
93: 
94: ## Writing components
95: 
96: Preact island (`components/NAME/`):
97: 
98: - `NAME.component.yml`: normal SDC props and slots.
99: - `NAME.twig`: `{{ island() }}`
100: - `NAME.tsx`: `export default function NAME(props) {}`. Import from `preact/hooks` or `react`, which resolve to Canvas' Preact.
101: 
102: Island sources of other modules extend this module's `tsconfig.json` (as `sdc_islands_preact_demo` and `sdc_islands_benchmark` do), so they compile with its JSX settings.
103: 
104: Preact Signals: depend on the `sdc_islands_preact/preact_signals` library and import from `@preact/signals`. It is vendored from npm and bound to Canvas' Preact through the import map. See `sdc_islands_preact_demo`'s `components/signal-counter/`: module-level signals in `store.ts` are shared by every island on the page, and signals used as JSX children update their text node without a re-render.
105: 
106: ## TypeScript / LSP
107: 
108: `tsconfig.json` (extends sdc_islands' tsconfig, which extends the root config) maps every Canvas import map specifier to the types of the package Canvas really ships. The type packages are pinned to Canvas' `package-lock.json` versions in `devDependencies`.
109: 
110: | Specifier                                                                                                                                          | Types                                           |
111: | -------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------- |
112: | `react`, `react-dom`, `react-dom/client`, `react/jsx-runtime`                                                                                      | `preact/compat`, `preact/jsx-runtime` (10.28.4) |
113: | `preact`, `preact/hooks`, `@preact/signals`                                                                                                        | `preact`, `@preact/signals`                     |
114: | `@/lib/utils`, `@/lib/FormattedText`, `@/lib/jsonapi-utils`, `@/lib/drupal-utils`, `next-image-standalone`, `drupal-canvas`, `drupal-canvas/react` | `drupal-canvas` 0.7.1                           |
115: | `@drupal-api-client/json-api-client`                                                                                                               | the package itself (1.4.0)                      |
116: | `swr`, `clsx`, `class-variance-authority`, `tailwind-merge`, `drupal-jsonapi-params`                                                               | the packages themselves                         |
117: 
118: ```sh
119: node_modules/.bin/tsc -p web/modules/custom/sdc_islands/modules/sdc_islands_preact/tsconfig.json --noEmit
120: ```
121: 
122: Code components stay `.jsx` like in Canvas; type their props with JSDoc (see `sdc_islands_preact_demo/fixtures/canvas/WtSsrTeaser.jsx`). The compiler reads the same tsconfig chain (`extends` included, `TypeScript\TsconfigReader`), so editor and output agree on JSX and decorator settings.
123: 
124: ## Data fetching (with the user's access rights): details
125: 
126: Code components fetch like the Canvas docs describe (`useJsonApiClient()` + `useSWR`, `usePageContext()`, `useSiteContext()`) or with this module's `useFetch()`. During server rendering:
127: 
128: 1. The sidecar renders with the same `canvasData` Canvas attaches for the component (its `dataDependencies`), inside the same providers as Canvas' island client.
129: 2. Neither the JSON:API client nor `fetch()` touches the network. The runtime replays what Drupal already fetched, records every other URL, and the sidecar returns the list to Drupal. Both the render and the fetcher round run with a per-render replayer (`node:async_hooks` `AsyncLocalStorage`), so concurrent renders cannot see each other's requests.
130: 3. Drupal fetches the URLs as internal sub-requests **in the current user's session** (sdc_islands' `src/Ssr/DataFetcher.php`). JSON:API requests keep their contract; a plain `fetch()` must pass sdc_islands' `src/Ssr/FetchPolicy.php`: same-origin `GET`/`HEAD` only, path below one of `fetch_prefixes` in `sdc_islands.ssr` (default `/jsonapi/` and `/system/menu/`), never `..`, the island route (`/sdc-islands/island/`), the current page, `/user/logout`, `/admin/`, `/core/`, `/_` or a non-http(s) URL. A render asks for at most 20 URLs and one response body is capped at 512 KB (truncated and logged). Entity, field, menu and query access apply, and cacheability bubbles into the page.
131: 4. The sidecar renders again with the responses as SWR fallback data. Drupal prints that data as `<script type="application/json" data-sdc-swr-fallback>` for hydration.
132: 
133: `useFetch(url, options)` is a thin wrapper around our `swr` wrapper (`js/fetch.ts`): the SWR key stays the URL, so the server fallback, revalidate-on-mount and `mutate` behave as usual. It returns SWR's result plus `pending` (`isLoading`) and `refresh` (`mutate`).
134: 
135: ```jsx
136: import { useFetch } from "@sdc-islands/fetch";
137: 
138: const { data, error, pending, refresh } = useFetch("/system/menu/main/linkset");
139: ```
140: 
141: Options: `method` (default `GET`; any other method is client-only and is never reported), `parse` (`json` or `text`; the default picks JSON for `*/json` and `+json` content types, text otherwise), `init` (`RequestInit`, passed through with `credentials: 'same-origin'`), `server: false` (nothing is recorded or prefetched; the browser still fetches normally) and any SWR option (`fallbackData`, `revalidateOnMount`, …). `@sdc-islands/fetch` is a global import map entry because component code lives under both `assets://astro-island/` and `assets://js/`.
142: 
143: Prefetching plain requests is on by default. `fetch_replay: false` (settings form, "Prefetch plain fetch() requests") restores the earlier behaviour: only JSON:API requests are prefetched, and everything else loads in the browser.
144: 
145: Non-JSON:API prefetches add the `user` cache context: menu links and listings depend on the visitor's roles, so a page rendered for an editor must not be cached for anonymous visitors. Anonymous users all have uid 0 and therefore share one page-cache entry, so the anonymous page cache still serves cached HTML.
146: 
147: `swr` resolves to `js/swr.ts` through import map scopes for code components and our islands. The wrapper adds `fallbackData` and otherwise uses Canvas' own build. A plain `fetch()` outside a render (or a URL the policy refuses) rejects, so the component loads that data in the browser; `node:` builtins are not importable in the runtime.
148: 
149: Render data whenever `data` is set: with prefetched data SWR still reports `isLoading` while it revalidates.
150: 
151: ## Configuration
152: 
153: Config `sdc_islands_preact.settings`:
154: 
155: - `code_components` (default `true`; cached output is invalidated on change): server-render Canvas code components. Toggle on `/admin/config/development/sdc-islands` ("Server-render Canvas code components"); the status report shows the current state. When off, code components render client-only, exactly as Canvas builds them (`client="only"`, no sidecar call). SDC islands from `island()` are always server-rendered.
156: 
157: With `drush cset`, pass booleans as YAML (`ddev drush cset --input-format=yaml sdc_islands_preact.settings code_components false`).
158: 
159: `fetch_replay` and `fetch_prefixes` stay in `sdc_islands.ssr`: the data fetching protocol belongs to sdc_islands.
160: 
161: ## Setup
162: 
163: ```sh
164: ddev exec -s viteplus vp install    # Preact, Canvas type packages, @preact/signals into this module's node_modules
165: ddev drush pm:enable --yes sdc_islands_preact
166: ddev drush asset-pipeline:build
167: ```
168: 
169: This module ships no components. The sub-module `sdc_islands_preact_demo` ([README](modules/sdc_islands_preact_demo/README.md)) adds `/sdc-islands/preact`, which shows example Preact SDCs, every directive, `server:defer` and a Canvas-style code component, and holds the Canvas fixtures; the recipe `sdc_islands_demo` adds the Canvas code component pages.
170: 
171: ## Removal
172: 
173: 1. Uninstall the modules that depend on it: `sdc_islands_preact_demo`, `sdc_islands_benchmark`.
174: 2. Uninstall the module. Components with a `NAME.tsx`/`NAME.jsx` source then have no renderer: `island()` logs a warning and prints only their `fallback` slot. Remove or rewrite them first. Canvas code components render client-only again, as Canvas builds them; those importing `@sdc-islands/fetch` fail in the browser, because the entry goes with the module. `sdc_islands_preact.settings` goes with it.

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/modules/sdc_islands_react/README.md",
  "offset": 1,
  "limit": 100
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/modules/sdc_islands_react/README.md, lines 1-98
1: # SDC islands: React
2: 
3: A `react` IslandRenderer plugin for `sdc_islands`: a component with a
4: `NAME.react.tsx` (or `NAME.react.jsx`) next to its `component.yml` is a React 19
5: island. It is server-rendered with `react-dom` and hydrated in the browser at
6: the moment the client directive names, through Canvas' `#type astro_island`.
7: 
8: Depends on `sdc_islands`, `asset_pipeline` and `canvas` (the island element and
9: its Astro runtime). `react` and `react-dom` are dependencies in this module's
10: `package.json`. Plugins `Plugin\SourceCompiler\ReactCompiler` and
11: `Plugin\IslandRenderer\ReactRenderer`, server renderer `ssr/renderers/react.mjs`,
12: browser client `js/client.react.tsx` (a build entry through
13: `Hook\AssetPipelineHooks`). It ships no components: the example components
14: and their page live in the sub-module `sdc_islands_react_demo`
15: ([README](modules/sdc_islands_react_demo/README.md)).
16: 
17: ## Why the `.react.tsx` suffix
18: 
19: Canvas' import map points `react` at Preact, and a plain `.tsx` with
20: `jsxImportSource: react` is a Preact island. Only the suffix marks a React
21: source; the `react` SourceCompiler claims it, and the renderer (`weight: -10`,
22: `compiler: react`) only takes files that compiler built.
23: 
24: ## One React, never Canvas' mapping
25: 
26: `build/transform.mjs` bundles `react`, `react-dom` and `scheduler` into both
27: passes of `asset_pipeline`'s `node/compile.mjs`, so nothing ever imports
28: `react` through the import map:
29: 
30: - **Browser:** every React island and `js/client.react.tsx` are built in one
31:   esbuild run, so they share one React chunk. That only holds while they have
32:   the same compiler options: islands must get their tsconfig settings from this
33:   module's `tsconfig.json` (extend it, add no compiler options). A second React
34:   would break every hook.
35: - **Server:** React is inside the islands' server build. The renderer module
36:   is loaded uncompiled by the SSR runtime and imports no React itself: the
37:   server build of each `.react.tsx` re-exports `renderToString` (from
38:   `react-dom/server.edge`) and `createElement` of the bundled instance, and the
39:   renderer uses those. So Preact and React islands render side by side in one
40:   sidecar process. No `ssrNative` packages.
41: 
42: Bare imports are bundled from the island's own directory, so React islands must
43: live where `react` resolves (this module or a package that depends on it).
44: 
45: ## Client directives
46: 
47: The island's `renderer-url` is `js/client.react.tsx` (Canvas' default is its
48: Preact client). With server markup it calls `hydrateRoot()`, with
49: `client:only` `createRoot()`; both unmount on `astro:unmount`. Slots arrive as
50: `<astro-slot>` elements, named slots as props, the default slot as `children`,
51: the same on server and client. Every island is a React root of its own, so it
52: gets a random `prefix` attribute (Astro's name) that the client passes as
53: `identifierPrefix`: `useId()` values stay unique on the page. The server
54: renders with a fixed placeholder prefix, which `ReactRenderer` replaces with
55: the island's prefix in the markup and the hoisted head tags, so the payload
56: stays the same and `PayloadCache` serves React islands too. The prefix is
57: cached with the island's SSR markup. `idle` and `visible` use
58: `sdc_islands/astro_directives`. Without a directive the island ships as HTML
59: only.
60: 
61: ## Head tags and the title
62: 
63: React 19 hoists `<title>`, `<meta>` and `<link>`. Without an `<html>` shell
64: `renderToString` prints them in front of the markup; the renderer wraps the
65: island in an `<sdc-react-root>` element to cut them off exactly and returns
66: them as `head` (`ssr/head.mjs`). The wrapper has a single child, so `useId()`
67: values match the client, which renders without it. Drupal filters the tags
68: (`HeadTags`) and prints them in `<head>`; a `<title>` only becomes the page
69: title for components that opt in (see the `sdc_islands` README).
70: 
71: When it hydrates, React adopts matching tags in `<head>` instead of adding new
72: ones. It does not dedupe across instances, though: each hydrated instance that
73: renders a `<title>` or `<meta>` adds its own. Render head tags from one
74: placement per page.
75: 
76: Limits: as for every renderer, head tags and the title are lost for
77: `sdc_islands_defer` fragments and BigPipe placeholders; CSS (an `import
78: './x.css'`) travels as a library and is not.
79: 
80: ## Module state and SSR
81: 
82: State shared by several islands goes into a module-level store in the
83: `.react.tsx` file, read with `useSyncExternalStore(subscribe, getSnapshot,
84: getServerSnapshot)` (`sdc_islands_react_demo`'s `shared-counter`). In the
85: browser every instance imports the module from the same URL, so it is
86: evaluated once and the instances share the store. In the sidecar, the module
87: scope lives as long as the process, across requests and users, so the server
88: render must only read: `getServerSnapshot` returns the initial value, never
89: the store's current one, and nothing writes during render. That also keeps
90: SSR and hydration in agreement: an island that hydrates after the store
91: changed (`client:visible`) renders the initial value while hydrating, then
92: React re-renders it with the current snapshot, without a hydration mismatch.
93: 
94: ## TypeScript
95: 
96: React 19 ships no type declarations, and `@types/react` is not a dependency
97: yet, so editors and `vp lint` report type errors for `react` imports and JSX in
98: `.react.tsx` files. The build is not affected.

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/LIMITATIONS.md",
  "offset": 1,
  "limit": 100
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/LIMITATIONS.md, lines 1-75
1: # Limitations
2: 
3: Known gaps of SDC islands and the asset pipeline compared to Astro. Each entry
4: says what fails, what to do instead, and where the work would go if the gap is
5: closed later.
6: 
7: ## CSS
8: 
9: What works today:
10: 
11: - **Global CSS:** `import './x.css'` from any island (Preact, Solid, React,
12:   Lit, …). The CSS becomes a styles library (`asset_pipeline/styles.<hash>`)
13:   and also reaches HTML-only islands, `server:defer` fragments and BigPipe
14:   placeholders. Svelte `:global()` works.
15: - **Scoped CSS:** Vue `<style scoped>`, Svelte `<style>`, Lit `static styles`
16:   (shadow DOM).
17: - **Theming:** CSS custom properties set by the theme or page reach every
18:   island, including Lit's shadow DOM.
19: 
20: Missing:
21: 
22: | Feature                                   | What happens                                                                                                                                 | Instead                                                                                                                          | Where a fix would go                                                                                                                       |
23: | ----------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------ |
24: | CSS Modules (`*.module.css`)              | Untested and undocumented. esbuild treats `.module.css` as `local-css` by default, so it probably works, but no demo covers SSR + hydration. | Use global CSS with a component prefix, or the framework's scoped CSS.                                                           | Demo + build test in `asset_pipeline`; document in its README.                                                                             |
25: | Vue `<style module>`                      | The build fails (rejected in `sdc_islands_vue/build/transform.mjs`).                                                                         | `<style scoped>`.                                                                                                                | `transform.mjs`: `compileStyle({modules: true})` and inject `$style` via `compileScript`.                                                  |
26: | Vue `v-bind()` in `<style>`               | Untested; the generated CSS variables may not survive our SSR + hydration.                                                                   | Bind a CSS custom property with `:style`.                                                                                        | Verify in `sdc_islands_vue` with a demo.                                                                                                   |
27: | Vue `<style lang="…">`, `<style src>`     | The build fails.                                                                                                                             | Plain CSS.                                                                                                                       | Needs a preprocessor dependency (Sass etc.); not planned.                                                                                  |
28: | `url()` to images or fonts in bundled CSS | The build fails: esbuild has no loader for `.png`, `.woff2`, … in `node/compile.mjs` and `BinaryEsbuild`.                                    | Put the file in the theme and reference it by an absolute path, or use an SDC sibling stylesheet (Drupal rewrites its `url()`s). | `file` loaders + `assetNames` in `asset_pipeline/node/compile.mjs` and `src/Esbuild/BinaryEsbuild.php`; keep emitted files with the build. |
29: | CSS of lazy-loaded chunks                 | CSS imported by a module loaded with dynamic `import()` gets its own CSS bundle that is never attached.                                      | Import that CSS from the island's entry module.                                                                                  | Manifest: record the CSS of dynamic chunks and add it to the entry's styles library.                                                       |
30: | Tailwind inside islands                   | `@import "tailwindcss"` in island-imported CSS is not processed.                                                                             | Use the page-level Tailwind library (`asset_pipeline_tailwind`).                                                                 | A Tailwind step for the styles library; not planned.                                                                                       |
31: | Per-page CSS inlining                     | Every styles library is a `<link>`; nothing is inlined like Astro's `inlineStylesheets`.                                                     | Drupal's CSS aggregation.                                                                                                        | Not planned.                                                                                                                               |
32: 
33: ## Server-side module state
34: 
35: The SSR sidecar renders in a pool of worker threads (`ssr/pool.mjs`). Each
36: thread imports the renderer modules and the components' server builds once
37: and keeps them, so everything at module level, and every global, is shared by
38: all renders of that thread: across requests and users. A thread renders one
39: payload at a time, so state that is set up and torn down within one render is
40: safe. State that outlives a render is not.
41: 
42: What the runtime isolates per render:
43: 
44: | State                                                                   | Status     | How                                                                                                                                                                          |
45: | ----------------------------------------------------------------------- | ---------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
46: | `fetch()` responses, recorded requests (`ssr/fetch-scope.mjs`)          | per render | `AsyncLocalStorage`; outside a render `fetch()` rejects. Verified across `await`, dynamic `import()`, timers, microtasks and `Promise.all` in Node and Bun worker threads.   |
47: | `Drupal.t()` / `Drupal.formatPlural()` translations (`ssr/drupal.mjs`)  | per render | `AsyncLocalStorage`, as above. The same translations are set as `globalThis.drupalTranslations` and restored around the render, where `@sdc-islands/translation` reads them: it is browser code and cannot use `AsyncLocalStorage`. |
48: | Import map (`ssr/resolve.mjs`)                                          | per render | Replaced, not merged, before each render; safe because a thread renders one payload at a time. The map is site configuration, not user data.                                 |
49: | Preact SWR store (`globalThis[Symbol.for('sdc_islands.swr')]`)          | per render | Installed only around each synchronous `renderToString()` pass and restored afterwards (`sdc_islands_preact/ssr/renderers/preact.mjs`); prefetched data goes in as fallback. |
50: | Preact Canvas providers, JSON:API client                                | per render | Created per render; the client's deserializer cache is created per `deserialize()` call.                                                                                     |
51: | React root, `useId()` prefix, `cache()`                                 | per render | `renderToString()` per render with the island's `identifierPrefix`; `cache()` outside React Server Components does not cache.                                                |
52: | Solid context, head registry, `renderId`                                | per render | `renderToString()` creates them per call, synchronously.                                                                                                                     |
53: | Vue app, `@unhead/vue` head                                             | per render | `createSSRApp()` and `createHead()` per render.                                                                                                                              |
54: | Svelte context and `<svelte:head>`                                      | per render | `render()` per call.                                                                                                                                                         |
55: | Lit element instances                                                   | per render | Created by `@lit-labs/ssr` per render; `connectedCallback()` does not run on the server.                                                                                     |
56: | Renderer modules, `ssrNative` packages, Lit's `customElements` registry | shared     | Code and class definitions only, no per-request data.                                                                                                                        |
57: | SSR result cache (`PayloadCache`)                                       | keyed      | Key is a hash of the whole payload (props, slots, import map, translations, Canvas data); rounds that carry user-fetched responses are never cached.                         |
58: | `window`, `document`                                                    | absent     | Stay undefined in every thread, also after Lit's DOM shim or `drupal-canvas/react` loaded, so SWR's server detection and `useFetch({ server: false })` keep working.         |
59: 
60: Shared, and only safe if component code follows these rules:
61: 
62: | Risk                                 | What happens                                                                                                                                                                                                                                                                                                                                                                                                               | Instead                                                                                                                                                                           |
63: | ------------------------------------ | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
64: | Module-level stores                  | A signal, `ref()`, store or variable at module level written during render keeps that value for the next request in the thread, which may be another user's.                                                                                                                                                                                                                                                               | Read the initial value on the server, write only in event handlers or effects (see the shared-counter demos). For per-render data use props, context or the framework's provider. |
65: | SWR's default cache (Preact)         | On the server SWR reads its module-level default cache before the prefetched fallback. Canvas' `swr` build exports only `useSWR`, so no per-render cache provider can be installed; the cache stays empty as long as nothing writes it during render. Calling the `mutate` returned by `useSWR()` (or `refresh` of `useFetch`) during render would put that user's data into every later render of the key in that thread. | Call `mutate`/`refresh` only in event handlers or effects.                                                                                                                        |
66: | Lazy `import()` during render (Node) | A module first imported during a render evaluates inside that render's `AsyncLocalStorage` scope: top-level `Drupal.t()` keeps that request's language, and a top-level `await fetch()` inside a replay scope keeps that user's response, for the thread's lifetime. Bun evaluates it outside the scope.                                                                                                                   | No `Drupal.t()` or `fetch()` at module top level; call them inside the component.                                                                                                 |
67: | Work that outlives a render          | A timer, interval or pending promise a component starts keeps running in the thread after the answer was sent, still inside its render's scope, and can write module state that later renders read.                                                                                                                                                                                                                        | Start timers and subscriptions in effects or `connectedCallback()`, which do not run on the server.                                                                               |
68: | Globals                              | Changes to `globalThis.Drupal` (e.g. `Drupal.theme`), Lit's `customElements` registry or other globals persist in the thread. Lit defines `globalThis.customElements` in every thread that rendered a Lit island, so it is no browser check.                                                                                                                                                                               | Don't assign globals during render; detect the browser with `typeof window`.                                                                                                      |
69: | Logs                                 | A component's error is logged by the sidecar with its message and stack; a message built from props ends up in the sidecar log.                                                                                                                                                                                                                                                                                            | Keep personal data out of error messages.                                                                                                                                         |
70: 
71: Worker recycling (`SDC_SSR_WORKER_MAX_RENDERS`, `SDC_SSR_WORKER_MAX_AGE`, see
72: the README) bounds how long such state can live, but does not prevent it: a
73: leak still reaches every render until the thread is replaced. Real isolation
74: per render (a `vm` context or a fresh thread per request) would cost the warm
75: module cache and is not implemented.

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/themes/custom/woldtwerk/css/tailwind.css",
  "offset": 1,
  "limit": 120
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/themes/custom/woldtwerk/css/tailwind.css, lines 1-120
1: /**
2:  * Tailwind source for woldtwerk, compiled by asset_pipeline_tailwind during
3:  * `drush asset-pipeline:build`. No Preflight: Drupal core handles the reset.
4:  */
5: @import "tailwindcss/theme.css" source(none);
6: @import "tailwindcss/utilities.css" source(none);
7: 
8: /* Canvas' bundled plugin provides the `prose` classes for rich text. */
9: @plugin "../../../../modules/contrib/canvas/packages/astro-hydration/dist/tailwindcss-typography.js";
10: 
11: /* Tokens switch on `html.dark`, so `dark:` must target that class, not the OS setting. */
12: @custom-variant dark (&:where(.dark, .dark *));
13: 
14: /* Drives the starfield rise by one sky height; `cqh` is the sky container's height. */
15: @keyframes u-star-bg-rise {
16:   to {
17:     transform: translateY(-100cqh);
18:   }
19: }
20: 
21: /* Colour-mode circle reveal: the old/new snapshots must blend normally and
22:    swap z-index with the theme so the right side covers during the reveal. */
23: ::view-transition-old(u-color-mode),
24: ::view-transition-new(u-color-mode) {
25:   animation: none;
26:   mix-blend-mode: normal;
27: }
28: ::view-transition-old(u-color-mode) {
29:   z-index: 1;
30: }
31: ::view-transition-new(u-color-mode) {
32:   z-index: 9999;
33: }
34: html.dark::view-transition-old(u-color-mode) {
35:   z-index: 9999;
36: }
37: html.dark::view-transition-new(u-color-mode) {
38:   z-index: 1;
39: }
40: 
41: /* Canvas sizes its preview iframe to the document height; neutralise the viewport-height main there. */
42: .u-canvas-preview #main-content {
43:   min-height: auto;
44: }
45: 
46: /* `inline` keeps the token references live so dark-mode values take effect. */
47: @theme inline {
48:   /* Colors. */
49:   --color-primary: var(--ui-color-primary);
50:   --color-foreground: var(--ui-color-text);
51:   --color-highlighted: var(--ui-color-text-highlighted);
52:   --color-toned: var(--ui-color-text-toned);
53:   --color-muted: var(--ui-color-text-muted);
54:   --color-dimmed: var(--ui-color-text-dimmed);
55:   --color-inverted: var(--ui-color-text-inverted);
56:   --color-surface: var(--ui-color-bg);
57:   --color-surface-muted: var(--ui-color-bg-muted);
58:   --color-surface-elevated: var(--ui-color-bg-elevated);
59:   --color-surface-accented: var(--ui-color-bg-accented);
60:   --color-surface-inverted: var(--ui-color-bg-inverted);
61:   --color-line: var(--ui-color-border);
62:   --color-line-muted: var(--ui-color-border-muted);
63:   --color-line-accented: var(--ui-color-border-accented);
64:   --color-line-inverted: var(--ui-color-border-inverted);
65: 
66:   /* Typography. */
67:   --font-sans: var(--ui-font-sans);
68:   --font-mono: var(--ui-font-mono);
69:   --text-sm: var(--ui-text-sm);
70:   --text-base: var(--ui-text-base);
71:   --text-lg: var(--ui-text-lg);
72:   --text-xl: var(--ui-text-xl);
73:   --text-3xl: var(--ui-text-3xl);
74:   --text-4xl: var(--ui-text-4xl);
75:   --text-5xl: var(--ui-text-5xl);
76:   --text-7xl: var(--ui-text-7xl);
77:   --tracking-tight: var(--ui-tracking-tight);
78:   --font-weight-medium: var(--ui-font-weight-medium);
79:   --font-weight-semibold: var(--ui-font-weight-semibold);
80:   --font-weight-bold: var(--ui-font-weight-bold);
81: 
82:   /* Layout: --container-page powers `max-w-page`. */
83:   --container-page: var(--ui-container);
84: 
85:   /* Motion. */
86:   --default-transition-duration: var(--ui-transition-duration);
87:   --default-transition-timing-function: var(--ui-transition-timing);
88:   --ease-out: var(--ui-ease-out);
89: }
90: 
91: @source "../components/**/*.{ts,tsx}";
92: @source "../templates/**/*.twig";
93: 
94: @layer base {
95:   *,
96:   *::before,
97:   *::after {
98:     box-sizing: border-box;
99:   }
100: 
101:   :root {
102:     hyphens: auto;
103:     -webkit-text-size-adjust: none;
104:     text-size-adjust: none;
105:     font-size: 16px;
106:     font-synthesis: none;
107:     text-rendering: optimizeLegibility;
108:     -webkit-font-smoothing: antialiased;
109:     -moz-osx-font-smoothing: grayscale;
110:   }
111: 
112:   /* Cross-fade between pages on same-origin navigations, like the live site. */
113:   @media (prefers-reduced-motion: no-preference) {
114:     @view-transition {
115:       navigation: auto;
116:     }
117:   }
118: 
119:   html {
120:     line-height: 1.5;
[Output truncated. Continue reading with offset: 121]

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/recipes/sdc_islands_demo/config/canvas.js_component.wt_ssr_teaser.yml",
  "offset": 1,
  "limit": 80
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/recipes/sdc_islands_demo/config/canvas.js_component.wt_ssr_teaser.yml, lines 1-31
1: langcode: de
2: status: true
3: dependencies: {}
4: machineName: sdc_ssr_teaser
5: name: 'WT SSR Teaser'
6: required:
7:   - title
8: props:
9:   title:
10:     type: string
11:     title: Title
12:     examples:
13:       - 'Server-rendered teaser'
14:   tagline:
15:     type: string
16:     title: Tagline
17:     examples:
18:       - 'Rendered by Node, hydrated by Preact'
19:   likes:
20:     type: integer
21:     title: Likes
22:     examples:
23:       - 3
24: slots: {}
25: js:
26:   original: "// A real Canvas code component (stored as js_component \"sdc_ssr_teaser\" by\n// create-demo.php). Written the way the Canvas editor expects: JSX, default\n// export, imports from Canvas' import map only.\nimport { useState } from 'react';\nimport { cn } from '@/lib/utils';\n\n/**\n * @param {{ title: string, tagline?: string, likes?: number }} props\n */\nexport default function WtSsrTeaser({ title, tagline, likes = 0 }) {\n  const [count, setCount] = useState(likes);\n  return (\n    <article className={cn('sdc-teaser', count > likes && 'is-liked')}>\n      <h2>{title}</h2>\n      {tagline && <p>{tagline}</p>}\n      <div className=\"sdc-teaser__actions\">\n        <button type=\"button\" className=\"sdc-teaser__like\" onClick={() => setCount(count + 1)}>\n          <span aria-hidden=\"true\">♥</span> Like\n        </button>\n        <output className=\"sdc-teaser__count\">{count} {count === 1 ? 'like' : 'likes'}</output>\n      </div>\n    </article>\n  );\n}\n"
27:   compiled: "import { jsx, jsxs } from \"react/jsx-runtime\";\nimport { useState } from \"react\";\nimport { cn } from \"@/lib/utils\";\nfunction WtSsrTeaser({ title, tagline, likes = 0 }) {\n  const [count, setCount] = useState(likes);\n  return /* @__PURE__ */ jsxs(\"article\", { className: cn(\"sdc-teaser\", count > likes && \"is-liked\"), children: [\n    /* @__PURE__ */ jsx(\"h2\", { children: title }),\n    tagline && /* @__PURE__ */ jsx(\"p\", { children: tagline }),\n    /* @__PURE__ */ jsxs(\"div\", { className: \"sdc-teaser__actions\", children: [\n      /* @__PURE__ */ jsxs(\"button\", { type: \"button\", className: \"sdc-teaser__like\", onClick: () => setCount(count + 1), children: [\n        /* @__PURE__ */ jsx(\"span\", { \"aria-hidden\": \"true\", children: \"\\u2665\" }),\n        \" Like\"\n      ] }),\n      /* @__PURE__ */ jsxs(\"output\", { className: \"sdc-teaser__count\", children: [\n        count,\n        \" \",\n        count === 1 ? \"like\" : \"likes\"\n      ] })\n    ] })\n  ] });\n}\nexport {\n  WtSsrTeaser as default\n};\n"
28: css:
29:   original: ".sdc-teaser{display:grid;gap:.6rem;margin-block-end:1rem;justify-items:start;padding:1.25rem;border:1px solid var(--sdc-line,#d9dce1);border-radius:.9rem}\n.sdc-teaser h2{margin:0;font-size:1.375rem;line-height:1.2}\n.sdc-teaser p{margin:0;color:var(--sdc-muted,#5b6270)}\n.sdc-teaser__actions{display:flex;flex-wrap:wrap;align-items:center;gap:.75rem;margin-block-start:.25rem}\n.sdc-teaser__like{display:inline-flex;align-items:center;gap:.4em;min-block-size:2.75rem;padding-inline:1.1rem;font:650 .9375rem/1 inherit;color:var(--sdc-key-ink,#241c00);background:var(--sdc-key-face,#ffd84d);border:1.5px solid var(--sdc-key-edge,#8a6500);border-radius:.6rem;box-shadow:0 .25rem 0 var(--sdc-key-edge,#8a6500);margin-block-end:.25rem;cursor:pointer;transition:translate 80ms ease-out,box-shadow 80ms ease-out,background-color 150ms}\n.sdc-teaser__like:hover{background:var(--sdc-key-face-hover,#ffe47e)}\n.sdc-teaser__like:active{translate:0 .25rem;box-shadow:none}\n.sdc-teaser__like:focus-visible{outline:3px solid var(--sdc-focus,#1f4fff);outline-offset:3px}\n.sdc-teaser.is-liked .sdc-teaser__like span{color:#c8102e}\n.sdc-teaser__count{padding:.4rem .65rem;font:500 .875rem/1.2 ui-monospace,monospace;font-variant-numeric:tabular-nums;background:var(--sdc-readout-bg,#eceef2);border-radius:.4rem;box-shadow:inset 0 1px 2px rgb(0 0 0/.14)}\n@media (prefers-reduced-motion:reduce){.sdc-teaser__like{transition:none}.sdc-teaser__like:active{translate:none}}\n"
30:   compiled: ".sdc-teaser{display:grid;gap:.6rem;margin-block-end:1rem;justify-items:start;padding:1.25rem;border:1px solid var(--sdc-line,#d9dce1);border-radius:.9rem}\n.sdc-teaser h2{margin:0;font-size:1.375rem;line-height:1.2}\n.sdc-teaser p{margin:0;color:var(--sdc-muted,#5b6270)}\n.sdc-teaser__actions{display:flex;flex-wrap:wrap;align-items:center;gap:.75rem;margin-block-start:.25rem}\n.sdc-teaser__like{display:inline-flex;align-items:center;gap:.4em;min-block-size:2.75rem;padding-inline:1.1rem;font:650 .9375rem/1 inherit;color:var(--sdc-key-ink,#241c00);background:var(--sdc-key-face,#ffd84d);border:1.5px solid var(--sdc-key-edge,#8a6500);border-radius:.6rem;box-shadow:0 .25rem 0 var(--sdc-key-edge,#8a6500);margin-block-end:.25rem;cursor:pointer;transition:translate 80ms ease-out,box-shadow 80ms ease-out,background-color 150ms}\n.sdc-teaser__like:hover{background:var(--sdc-key-face-hover,#ffe47e)}\n.sdc-teaser__like:active{translate:0 .25rem;box-shadow:none}\n.sdc-teaser__like:focus-visible{outline:3px solid var(--sdc-focus,#1f4fff);outline-offset:3px}\n.sdc-teaser.is-liked .sdc-teaser__like span{color:#c8102e}\n.sdc-teaser__count{padding:.4rem .65rem;font:500 .875rem/1.2 ui-monospace,monospace;font-variant-numeric:tabular-nums;background:var(--sdc-readout-bg,#eceef2);border-radius:.4rem;box-shadow:inset 0 1px 2px rgb(0 0 0/.14)}\n@media (prefers-reduced-motion:reduce){.sdc-teaser__like{transition:none}.sdc-teaser__like:active{translate:none}}\n"
31: dataDependencies: {}

**Tool: grep**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/composer.lock",
  "pattern": "\"name\": \"drupal/canvas\"",
  "literal": true,
  "limit": 5
}
```

Found 1 matches
/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/composer.lock:
  Line 1199:             "name": "drupal/canvas",


---

## Assistant

_Thinking:_

Should read lock version lines around.

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/composer.lock",
  "offset": 1195,
  "limit": 35
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/composer.lock, lines 1195-1229
1195:             },
1196:             "published-time": "2026-10-23T13:06:51+00:00"
1197:         },
1198:         {
1199:             "name": "drupal/canvas",
1200:             "version": "1.13.0",
1201:             "source": {
1202:                 "type": "git",
1203:                 "url": "https://git.drupalcode.org/project/canvas.git",
1204:                 "reference": "1.13.0"
1205:             },
1206:             "dist": {
1207:                 "type": "zip",
1208:                 "url": "https://ftp.drupal.org/files/projects/canvas-1.13.0.zip",
1209:                 "reference": "1.13.0",
1210:                 "shasum": "93d80cd41386cc1034ce729320b44ce83ea72fc5"
1211:             },
1212:             "require": {
1213:                 "drupal/core": "^11.3",
1214:                 "justinrainbow/json-schema": "^6.8.0"
1215:             },
1216:             "require-dev": {
1217:                 "devizzent/cebe-php-openapi": "^1.1.4",
1218:                 "drupal/ai": "^1.4.0",
1219:                 "drupal/ai_agents": "^1.3.3",
1220:                 "drupal/ai_agents_test": "^1.0@alpha",
1221:                 "drupal/canvas_ai": "*",
1222:                 "drupal/coder": "^8",
1223:                 "drupal/consumers": "*",
1224:                 "drupal/custom_elements": "^3.5.0",
1225:                 "drupal/jsonapi_menu_items": "^1.2.8",
1226:                 "drupal/metatag": "^2.1",
1227:                 "drupal/pathauto": "^1.13",
1228:                 "drupal/search_api": "^1",
1229:                 "drupal/simple_oauth": "^6.1.0",
[Output truncated. Continue reading with offset: 1230]

---

## Assistant

_Thinking:_

Canvas 1.13 supports SSR built-in via Deno perhaps repo custom integration older but fine. Should decide precise compatibility with Radix Preact. Official Canvas local codebase supports third-party package dependencies bundled with component. Does that mean Radix works under Preact compat? Many Radix UI components work with Preact compat? Should investigate. shadcn is copy code not package; can adapt imports and aliases. Some shadcn newer base-ui? By 2026 shadcn uses Radix or Base UI depending. Should be current docs. User likely asks generic; perhaps User expects "yes using drupal/ui recipe exactly does this" and easy. But repo specifics and official evidence important. I'll analyze possibilities:

1. Use existing `drupal/ui` recipe: brings shadcn component library to Canvas, requires Canvas ^1.4, current repo Canvas 1.13 meets. But requires canvas_oauth and simple_oauth and drupal_cms_media ^2, perhaps present drupal/cms so likely. It sets Stark public theme and homepage etc, undesirable to apply to existing site. It may overwrite theme/regions. Could use as reference or selectively port components rather than apply recipe wholesale. It's dev only no supported stable release. I should mention proof of concept not production recommendation.

2. Roll own local code components using `@drupal-canvas/create` and shadcn CLI. Canvas 1.13 local codebase supports packages and Tailwind 4. shadcn components built with React APIs might work with Preact compat but need test per component. Third-party dependencies allowed by local CLI and bundled. However repo's current custom SSR compilation/import map maybe only existing in-browser code components; local codebase push compiled imports may include Radix bundled. Official docs say packages built with component. Preact compat includes react-dom mapped? local Canvas supports React-compatible. Should know Canvas CLI bundles dependencies and import maps external? Could fetch docs or inspect code for package dependencies. If local CLI builds Radix into component maybe works. Stock shadcn import alias `@/lib/utils` exactly available. `@/components/ui/...` relative nesting is problematic: Canvas components must directly inside componentDir, no grouping folders. Stock shadcn components use relative paths e.g `import { cn } from "@/lib/utils"` and `import * as DialogPrimitive from "@radix-ui/react-dialog"` okay. But internal composed components like `calendar` imports `button` from `@/components/ui/button` which conflicts with no grouping folders. Should put shared UI primitives outside components? The Canvas CLI scans every direct folder in componentDir as code component. Typical shadcn structure `src/components/ui/button.tsx` doesn't match required `src/components/button` and nested grouping not supported. Could use `src/ui` shared code outside componentDir and import as `@/ui/button`, then expose Canvas wrapper per component with metadata. Or configure `componentDir` to `src/components/ui` and aliasBaseDir `src`, then `@/components` namespace maps to componentDir (perhaps `@/components/button`, not `@/components/ui/button`). Should adjust imports. shadcn CLI can configure aliases in components.json (`components`: `@/components`, `ui`: `@/components/ui`, `lib`: `@/lib/utils`, hooks). Could set ui `@/ui` outside? Stock CLI expects? I can manually adapt.

3. Pure presentational components Button, Badge, Card, Input etc no Radix mostly Slot from @radix-ui/react-slot for Button asChild. Can omit asChild or use Radix package if Preact compat. Interactive Dialog/Dropdown/Tooltip etc need testing portals, focus, SSR. Many use useLayoutEffect warnings but Preact compat works perhaps. Alternative use Preact-compatible primitives or native HTML per project guidelines (`dialog`, `popover`, `details`). User asks "Could we use shadcn with canvas code components?" Likely response yes, with caveats, recommend shadcn as source + Preact compatible components. Should not overfocus on repo SDC irrelevant. Could say:
- Yes. Canvas code components use Preact with React compat, Tailwind 4, clsx, cva, tailwind-merge built in—most of shadcn stack already there.
- Use local codebase, not in-browser editor, because shadcn generates multiple files and Radix dependencies. Canvas CLI supports third-party dependencies and Tailwind build.
- Don't run `npx shadcn add ...` and assume done. Restructure to one Canvas component per direct componentDir folder; move shared shadcn primitives/helpers to `@/lib`/`@/ui`; global CSS tokens in `src/global.css`, no CSS side effect imports.
- Stock React/Radix components need individual validation with Preact + SSR/hydration; static/simple components easiest. Browser-only APIs only in effects/event handlers. If I need guaranteed full React/Radix semantics use repo's `.react.tsx` SDC React islands, but those aren't Canvas code components (so not answer if requiring Canvas).
- Existing theme token mapping adapt to shadcn variables or preserve current `--ui-*` tokens to avoid two design systems. Tailwind source scanning issue? Official Canvas CLI runs own Tailwind and global CSS; repo theme has `@source` only SDC sources, but Canvas code components have own compiled CSS and Canvas global. Should clarify if using current theme global pipeline, code component-only classes need Canvas's own global CSS or sources. If local Canvas codebase, its CLI handles Tailwind scanning. Existing demo code components use CSS stored in config. If adding shadcn in in-browser editor, Tailwind default Canvas global is available and may compile utilities? Docs say Tailwind 4 available to all components by default, global CSS all pages. In current repo theme may override? Canvas CSS config `canvas.asset_library.global`? Should see current config global CSS. Search direct `canvas.asset_library.global` files.

Yes. **Canvas is a good fit for most of shadcn’s stack**, but stock shadcn components should be treated as source to adapt, not as a drop-in package.

### What already fits

Canvas code components provide:

- **Preact with React compatibility**, so shadcn-style JSX works.
- **Tailwind CSS 4**
- **`clsx`**, **`class-variance-authority`**, and **`tailwind-merge`**
- Canvas props and slots for exposing components to editors

That covers components such as buttons, badges, cards, alerts, and much of shadcn’s styling approach particularly well.

### What needs adaptation

- **Use a local Canvas codebase.** shadcn adds multiple source files and often Radix dependencies; the in-browser editor is not the right workflow for that.
- **Restructure the generated files.** Canvas expects each code component directly inside its configured component directory. Shared helpers can live under `@/lib`; nested `@/components/ui/...` imports may need changing.
- **Put shadcn’s design tokens in Canvas’s global CSS**, ideally mapped to our existing `--ui-*` tokens rather than maintaining two competing design systems.
- **Test Radix components individually.** Dialogs, dropdowns, tooltips, and similar components rely more heavily on React DOM, portals, focus management, and browser APIs. Preact compatibility may be sufficient, but it is not something I would assume for the whole library.
- **Keep SSR in mind.** Our integration server-renders Canvas code components. `window` and `document` must only be accessed in effects or event handlers, not during rendering.

There is also a [Drupal UI recipe](https://www.drupal.org/project/ui) that specifically ports shadcn primitives to Canvas code components, so this is proven territory. However, it currently has no supported stable release and applies broader site changes, so I would **borrow components or ideas from it rather than apply the whole recipe to this site**.

My recommendation: start with **Button, Badge, and Card**, using Canvas’s local-code workflow and our existing tokens. Validate those in Canvas preview, SSR, and hydration before attempting Radix-heavy components. For anything that proves incompatible, keep the shadcn visual API but replace the primitive with native HTML such as `<dialog>` or the Popover API.

---

## User

Can I render code components from PHP 
render arrays?

---

## Assistant

_Thinking:_

New question. Should respond specifically Drupal Canvas code components render arrays PHP. Should investigate current Canvas API 1.13 and repo modules. Could be #type astro_island or canvas_code_component? Should know. User asks can I render code components from PHP render arrays. Should be exact. I should research code. I have skills loaded. Should inspect contrib Canvas source known paths. Search symbols for render element and JsComponent. Use grep dedicated, possibly delegate grep subagent per instructions. This is factual architecture; main can grep known folder perhaps not broad. I need exact render array syntax. Canvas uses `#type => 'canvas_code_component'`? I'll recall Drupal Canvas/Experience Builder. In XB, render elements:
- `#type => 'experience_builder_code_component'`? Previous XB had `xb_code_component`.
From repo README says Canvas `#type astro_island` and CodeComponentData. Perhaps direct render array:
```
$build = [
 '#type' => 'canvas_code_component',
 '#component_id' => '...',
 '#props' => ...
]
```
Should confirm.

Search contrib canvas for `code_component` render element and `astro_island`. Use grep subagent perhaps 2 independent: one inspect Canvas public API for PHP rendering JS code component, one inspect current repo examples. Could use `grep` tool directly, narrow paths. Instructions say delegate discovery and checks. I'll spawn grep agent for call sites/references and read elementInfo known file if locate. Perhaps use subagent search to find exact supported method and caveats (config entity id, props slots, dataDependencies, caching, hydration). I can in parallel inspect file tree for Canvas src/Element. `glob web/modules/contrib/canvas/src/Element/*.php` known. Also grep. I'll do parallel direct glob + subagent search.

I’ll check Canvas 1.13’s render-element API and the project’s SSR integration so I can give you the exact render-array shape, including how props and slots are passed.

**Tool: glob**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk",
  "pattern": "web/modules/contrib/canvas/src/Element/*.php"
}
```

No files found

**Tool: subagent**

**Input:**
```json
{
  "agent": "search",
  "description": "Find PHP code component rendering",
  "prompt": "Read-only research in this Drupal repo. User asks whether Drupal Canvas JavaScript code components can be rendered directly from PHP render arrays. Installed Canvas version is 1.13.0. Find the exact supported render element/plugin and a working render-array example, including component ID/machine name, props, slots, client directives/hydration, and cache metadata requirements. Inspect web/modules/contrib/canvas and this repo's custom sdc_islands integration for relevant tests/examples. Distinguish public/stable APIs from internal implementation and identify any caveats when rendering outside Canvas pages. Do not edit or run broad tests. Return concise findings with exact file paths and line references."
}
```

The subagent is working in the background (sessionID: ses_dcece3a59ffeY1Zva2R6wKeaOs). You will receive a <background-result kind="subagent"> message when it goes idle, and again after each later round of work.
DO NOT sleep, poll, proactively check on its progress, or duplicate this subagent's work.
Work on non-overlapping tasks, or briefly tell the user what you launched and end your response.
To send it follow-ups or change its instructions while it runs, call subagent again with this sessionID.

**Tool: grep**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas",
  "pattern": "'#type' => 'astro_island'|\"#type\" => \"astro_island\"|'#type' => 'canvas|\"#type\" => \"canvas",
  "include": "*.php",
  "limit": 100
}
```

Found 10 matches
/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Element/AstroIsland.php:
  Line 55:  *   '#type' => 'astro_island',


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/modules/canvas_ssr/tests/src/Kernel/RenderTrait.php:
  Line 65:       '#type' => 'astro_island',


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/modules/canvas_ssr/tests/src/Kernel/Fetch/SameSiteFetchTest.php:
  Line 319:           '#type' => 'astro_island',


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/modules/canvas_headless/tests/src/Kernel/ExternalComponentSyncTest.php:
  Line 547:         '#type' => 'astro_island',


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/modules/canvas_ssr/tests/src/Kernel/Element/AstroIslandSsrTest.php:
  Line 285:           '#type' => 'astro_island',

  Line 292:               '#type' => 'astro_island',


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/tests/src/Kernel/Plugin/Field/FieldType/ComponentTreeItemListTest.php:
  Line 1268:                                       '#type' => 'astro_island',

  Line 1348:                                       '#type' => 'astro_island',


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/tests/src/Kernel/Element/AstroIslandTest.php:
  Line 244:         '#type' => 'astro_island',


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/JsComponent.php:
  Line 739:       '#type' => 'astro_island',


---

## Assistant

_Thinking:_

I can read AstroIsland doc and JsComponent around build and tests.

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Element/AstroIsland.php",
  "offset": 1,
  "limit": 240
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Element/AstroIsland.php, lines 1-240
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Drupal\canvas\Element;
6: 
7: use Drupal\canvas\GlobalImports;
8: use Drupal\Component\Utility\Html;
9: use Drupal\Component\Uuid\UuidInterface;
10: use Drupal\Core\Asset\LibraryDiscoveryInterface;
11: use Drupal\Core\Render\Attribute\RenderElement;
12: use Drupal\Core\Render\Element\RenderElementBase;
13: use Drupal\Core\Template\Attribute;
14: 
15: /**
16:  * Provides a render element for an Astro island web component.
17:  *
18:  * @see https://docs.astro.build/en/concepts/islands/
19:  *
20:  * Properties:
21:  * - #uuid: A unique ID for this island.
22:  * - #component_url: URL of component to hydrate. This will be a JavaScript
23:  *   file.
24:  * - #name: A name for the component.
25:  * - #machine_name: Machine name of the source component.
26:  * - #props: Array of properties for the JavaScript component where the keys are
27:  *   the prop names and the values are the prop values. Only values that can be
28:  *   serialized to JSON are supported - such as scalar values or objects that
29:  *   implement \JsonSerializable.
30:  *   #slots: Array of child slots for the JavaScript component. The slots are
31:  *   keyed by their name. In the case of frameworks like React and Preact that
32:  *   only support a single child slot, this slot should be named 'default'. The
33:  *   values represent the content to be rendered into the slot and should be
34:  *   valid render arrays or a string. String values will be treated as plain
35:  *   text.
36:  * - #preview: A boolean to indicate whether the rendered component should use
37:  *   the draft version. Defaults to FALSE.
38:  * - #framework: Name of the framework to use when rehydrating. Only 'preact' is
39:  *   supported at present.
40:  * - #import_maps: Keyed array of importmap entries where the keys are the bare
41:  *   import names and the values are the resolved URL.
42:  * - #inner_html: Twig template fragment rendered inside the canvas-island
43:  *   wrapper, before slot templates. Defaults to the script tags that load the
44:  *   renderer and component bundles.
45:  * - #attributes: Optional extra attributes (an array or an Attribute object)
46:  *   to merge into the canvas-island wrapper. Overrides the defaults when keys
47:  *   collide.
48:  *
49:  * @see \Drupal\canvas\Render\ImportMapResponseAttachmentsProcessor::processAttachments
50:  * @see https://developer.mozilla.org/en-US/docs/Web/HTML/Element/script/type/importmap
51:  *
52:  * Usage example:
53:  * @code
54:  * $build['recital_final'] = [
55:  *   '#type' => 'astro_island',
56:  *   '#uuid' => 'da6bf2a2-3d4b-42a2-bb05-03a0e33a2d79',
57:  *   '#name' => 'Jazz Hands (elite)',
58:  *   '#machine_name' => 'jazz_hands_elite',
59:  *   '#component_url' => '/uri/to/jazz-hands-elite.js',
60:  *   '#props' => [
61:  *     'oscillation_size' => 'extremely_animated',
62:  *     'oscillations' => 12,
63:  *     'finale_routine' => ['jump:large', 'splits:full', 'fist_pump'],
64:  *    ],
65:  *   '#slots' => [
66:  *     'default' => "We're off to the regionals Janet!',
67:  *    ],
68:  *   '#import_maps' => [
69:  *     'preact' => '/path/to/preact.js',
70:  *     'emoji' => '/path/to/emoji.js',
71:  *   ],
72:  * ];
73:  * @endcode
74:  */
75: #[RenderElement(self::PLUGIN_ID)]
76: class AstroIsland extends RenderElementBase {
77: 
78:   public const PLUGIN_ID = 'astro_island';
79: 
80:   /**
81:    * Prop keys reserved for Canvas.
82:    */
83:   protected const CANVAS_INTERNAL_PROP_KEYS = ['canvas_uuid', 'canvas_slot_ids', 'canvas_is_preview'];
84: 
85:   /**
86:    * {@inheritdoc}
87:    */
88:   public function getInfo() {
89:     return [
90:       '#pre_render' => [
91:         [static::class, 'preRenderIsland'],
92:       ],
93:       '#machine_name' => NULL,
94:       '#slots' => [],
95:       '#props' => [],
96:       '#framework' => 'preact',
97:       '#preview' => FALSE,
98: 
99:       // Reduce layout shift by blocking further document rendering until the
100:       // renderer-url and component-url scripts are loaded, so that fetching
101:       // them doesn't add delay between a rendering with the island blank and
102:       // the hydrated rendering. This doesn't eliminate layout shift entirely,
103:       // because with Astro's client="only" directive, Astro waits until the
104:       // entire page is loaded before hydrating islands.
105:       // @todo Investigate if it's possible to hydrate islands immediately
106:       //   after the <canvas-island> element is parsed rather than on page load.
107:       '#inner_html' => '<script type="module" src="{{ __aie_renderer }}" blocking="render"></script>'
108:       . '<script type="module" src="{{ __aie_component_url }}" blocking="render"></script>',
109:     ];
110:   }
111: 
112:   /**
113:    * Pre-render callback.
114:    */
115:   public static function preRenderIsland(array $element): array {
116:     $component_url = $element['#component_url'] ?? NULL;
117:     if ($component_url === NULL) {
118:       return ['#plain_text' => \sprintf('You must pass a #component_url for an element of #type %s', self::PLUGIN_ID)];
119:     }
120: 
121:     $component_name = $element['#name'] ?? NULL;
122:     if ($component_name === NULL) {
123:       return ['#plain_text' => \sprintf('You must pass a #name for an element of #type %s', self::PLUGIN_ID)];
124:     }
125: 
126:     $renderer_url = static::buildRendererUrl();
127:     $attributes = new Attribute([
128:       'uid' => $element['#uuid'] ?? \Drupal::service(UuidInterface::class)->generate(),
129:       'component-url' => $component_url,
130:       'component-export' => 'default',
131:       'renderer-url' => $renderer_url,
132:       'props' => \json_encode(static::buildProps($element), JSON_THROW_ON_ERROR),
133:       'ssr' => '',
134:       'client' => 'only',
135:       'opts' => \json_encode([
136:         'name' => $component_name,
137:         'value' => $element['#framework'] ?? 'preact',
138:       ], JSON_THROW_ON_ERROR),
139:     ]);
140:     if (!empty($element['#slots'])) {
141:       $attributes->setAttribute('await-children', '');
142:     }
143:     if (!empty($element['#attributes'])) {
144:       $extra_attributes = $element['#attributes'];
145:       $attributes->merge($extra_attributes instanceof Attribute ? $extra_attributes : new Attribute($extra_attributes));
146:     }
147: 
148:     $element['#attached']['library'][] = 'canvas/astro.hydration';
149: 
150:     // Return this as a new child element so that process callbacks are executed
151:     // for the new render array.
152:     $element['inline-template'] = [
153:       '#type' => 'inline_template',
154:       '#template' => static::generateTemplate(
155:         \array_keys($element['#slots'] ?? []),
156:         $element['#inner_html'] ?? '',
157:       ),
158:       '#context' => [
159:         // Prefix all context variables with __aie to avoid collisions with
160:         // slots.
161:         '__aie_attributes' => $attributes,
162:         '__aie_renderer' => $renderer_url,
163:         '__aie_component_url' => $component_url,
164:         // Add slots as named variables so the point they're printed can be
165:         // wrapped by CanvasWrapperNode and any passed meta props to enable
166:         // CanvasWrapperNode to wrap slots with HTML comments.
167:       ] + \array_map(static fn(array|string $slot) => \is_array($slot) ? $slot : ['#plain_text' => $slot], $element['#slots'] ?? []) +
168:       \array_intersect_key($element['#props'] ?? [], \array_flip(self::CANVAS_INTERNAL_PROP_KEYS)),
169:     ];
170: 
171:     // Scope any import-maps.
172:     if (\array_key_exists('#import_maps', $element)) {
173:       // Convert these to attachments that can be processed.
174:       // @see \Drupal\canvas\Render\ImportMapResponseAttachmentsProcessor::processAttachments
175:       $element['#attached']['import_maps'] = $element['#import_maps'];
176:     }
177:     $element['#attached']['html_head_link'][] = [
178:       [
179:         'rel' => 'modulepreload',
180:         'fetchpriority' => 'high',
181:         'href' => $component_url,
182:       ],
183:     ];
184:     return $element;
185:   }
186: 
187:   /**
188:    * Builds the renderer URL with cache-busting query string.
189:    */
190:   protected static function buildRendererUrl(): string {
191:     $client = \Drupal::service(LibraryDiscoveryInterface::class)->getLibraryByName('canvas', 'astro.client');
192:     \assert(isset($client['js'][0]['data']) && count($client['js']) === 1);
193:     // We handle manually adding this library, so we need to handle the cache
194:     // busting too.
195:     return base_path() . $client['js'][0]['data'] . '?' . \Drupal::service(GlobalImports::class)->getQueryString();
196:   }
197: 
198:   /**
199:    * Builds the props payload that gets JSON-encoded into the props="" attr.
200:    *
201:    * @param array<string, mixed> $element
202:    *   The render element.
203:    *
204:    * @return array<string, string>|\stdClass
205:    *   Mapped props ready for JSON encoding. Each prop value is itself a JSON
206:    *   string so Astro can transport it without Astro-custom reviver tags.
207:    *   \stdClass when empty so the encoded value is {} rather than [].
208:    */
209:   protected static function buildProps(array $element): array|\stdClass {
210:     $mapped = \array_map(
211:       static fn(mixed $prop_value): string => \json_encode($prop_value, JSON_THROW_ON_ERROR),
212:       \array_diff_key($element['#props'] ?? [], \array_flip(self::CANVAS_INTERNAL_PROP_KEYS))
213:     );
214:     return \count($mapped) === 0 ? new \stdClass() : $mapped;
215:   }
216: 
217:   /**
218:    * Builds inline template.
219:    *
220:    * @param string[]|int[] $slot_names
221:    *   Slot names.
222:    * @param string $inner_html
223:    *   Twig template fragment spliced inside the canvas-island wrapper before
224:    *   the slot templates.
225:    *
226:    * @return string
227:    */
228:   protected static function generateTemplate(array $slot_names, string $inner_html): string {
229:     $template = '<canvas-island{{ __aie_attributes }}>' . $inner_html;
230:     foreach ($slot_names as $slot_name) {
231:       // Prevent XSS via malicious render array.
232:       $escaped_slot_name = Html::escape((string) $slot_name);
233:       if ($slot_name === 'default' || $slot_name === 'children') {
234:         $template .= \sprintf('<template data-astro-template>{{ %s }}</template>', $escaped_slot_name);
235:         continue;
236:       }
237:       $template .= \sprintf('<template data-astro-template="%s">{{ %s }}</template>', $escaped_slot_name, $escaped_slot_name);
238:     }
239:     $template .= '</canvas-island>';
240:     return $template;
[Output truncated. Continue reading with offset: 241]

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/JsComponent.php",
  "offset": 650,
  "limit": 160
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/JsComponent.php, lines 650-809
650:         [
651:           'rel' => 'modulepreload',
652:           'fetchpriority' => 'high',
653:           'href' => $url . '?' . $this->globalImports->getQueryString(),
654:         ],
655:       ];
656:     }
657:     if ($global_brand_kit instanceof BrandKit) {
658:       foreach ($this->getFontPreloadLinks($global_brand_kit) as $font_preload) {
659:         $build['#attached']['html_head_link'][] = [
660:           $font_preload,
661:         ];
662:       }
663:     }
664:     if ($isPreview && !$autoSave->isEmpty()) {
665:       \assert($autoSave->entity instanceof JavaScriptComponent);
666:       $component = $autoSave->entity;
667:     }
668:     if ($isPreview) {
669:       $build['#cache']['tags'][] = AutoSaveManager::CACHE_TAG;
670:       // Always attach the draft asset library when loading the preview: avoid
671:       // race conditions; let the controller handle it for us.
672:       // @see \Drupal\canvas\Controller\ApiConfigAutoSaveControllers::getCss()
673:       $build['#attached']['library'][] = 'canvas/asset_library.' . AssetLibrary::GLOBAL_ID . '.draft';
674:       $build['#attached']['library'][] = 'canvas/brand_kit.' . BrandKit::GLOBAL_ID . '.draft';
675:     }
676:     else {
677:       $build['#attached']['library'][] = 'canvas/asset_library.' . AssetLibrary::GLOBAL_ID;
678:       $build['#attached']['library'][] = 'canvas/brand_kit.' . BrandKit::GLOBAL_ID;
679:     }
680: 
681:     $valid_props = $component->getProps() ?? [];
682: 
683:     [$props, $props_bubbleable_metadata] = self::getResolvedPropsAndBubbleableMetadata(\array_intersect_key($inputs[self::EXPLICIT_INPUT_NAME] ?? [], $valid_props), $prop_schemas);
684: 
685:     // Explicit inputs for required props for both the auto-saved version and
686:     // the live versions, including cacheability and attachments.
687:     if ($isPreview) {
688:       $props += $published_required_props;
689:       $props_bubbleable_metadata = $props_bubbleable_metadata->merge($published_required_props_bubbleable_metadata);
690:     }
691: 
692:     // Match SDC's developer-only validation of props.
693:     // @see \Drupal\Core\Template\ComponentsTwigExtension::validateProps()
694:     // Any InvalidComponentException propagates to RenderSafeComponentContainer
695:     // which in preview mode renders an empty container (no error text) so the
696:     // canvas-island stays visible while the user corrects the value.
697:     // @see \Drupal\canvas\Element\RenderSafeComponentContainer::handleComponentException()
698:     // @see https://www.drupal.org/project/canvas/issues/3583639
699:     $props_for_validation = $this->substituteColorPropsForValidation($props, $prop_schemas);
700:     \assert($this->componentValidator->validateProps($props_for_validation, $this->getComponentPlugin()));
701: 
702:     $bubbleable_metadata = BubbleableMetadata::createFromRenderArray($build)
703:       ->addCacheableDependency($component)
704:       ->merge($props_bubbleable_metadata);
705:     if ($headless_settings !== NULL) {
706:       $bubbleable_metadata->addCacheableDependency($headless_settings);
707:     }
708:     // `useTranslation()` reads the translations of the strings this component
709:     // and the components it imports pass to `t()` and `formatPlural()`.
710:     // @see packages/drupal-canvas/src/drupal-settings.ts
711:     $translatables = [$component];
712:     foreach ($dependencies as $dependency) {
713:       $translatable = $isPreview ? ($this->loadAutoSaveEntity($dependency, TRUE)->entity ?? $dependency) : $dependency;
714:       \assert($translatable instanceof JavaScriptComponent);
715:       $translatables[] = $translatable;
716:       // Including indirect imports, which this component's cache tags miss.
717:       $bubbleable_metadata->addCacheableDependency($translatable);
718:     }
719:     $translations = $this->codeComponentDataProvider->getCanvasDataTranslationsV0($translatables, $bubbleable_metadata);
720:     if ($translations !== []) {
721:       $bubbleable_metadata->addAttachments(['drupalSettings' => [CodeComponentDataProvider::CANVAS_DATA_KEY => $translations]]);
722:     }
723:     // When this component reads `canvasData.v0.mainEntity`, its data embeds the
724:     // per-language translation list, derived from the enabled-language list and
725:     // the URL negotiation config. Rebuild it when either changes.
726:     if (\in_array('canvas/canvasData.v0.mainEntity', $component->getAssetLibraryDependencies(), TRUE)) {
727:       $bubbleable_metadata->addCacheTags(['config:configurable_language_list', 'config:language.negotiation']);
728:       // The data also embeds per-translation view access results. Their
729:       // cacheability (e.g. the `user.permissions` cache context) must be
730:       // bubbled here: the data itself is attached in hook_js_settings_alter(),
731:       // which runs during asset rendering, outside the render pipeline. The
732:       // returned data is discarded; it is recomputed there.
733:       // @see \Drupal\canvas\Hook\ComponentSourceHooks::jsSettingsAlter()
734:       $this->codeComponentDataProvider->getCanvasDataMainEntityV0($bubbleable_metadata);
735:     }
736:     $bubbleable_metadata->applyTo($build);
737: 
738:     return $build + [
739:       '#type' => 'astro_island',
740:       '#uuid' => $componentUuid,
741:       '#import_maps' => $import_maps,
742:       '#name' => $component->label(),
743:       '#machine_name' => $component->id(),
744:       '#component_url' => $component_url,
745:       '#props' => $props + [
746:         'canvas_uuid' => $componentUuid,
747:         'canvas_slot_ids' => \array_keys($slot_definitions),
748:         'canvas_is_preview' => $isPreview,
749:       ],
750:       // The island's client renderer configures the shared JSON:API client to
751:       // read working copies in previews, through the editor's Drupal session.
752:       // @see packages/astro-hydration/src/lib/canvas-client.ts
753:       '#attributes' => $isPreview ? ['data-canvas-preview' => 'true'] : [],
754:     ];
755:   }
756: 
757:   /**
758:    * {@inheritdoc}
759:    */
760:   public function setSlots(array &$build, array $slots): void {
761:     $build['#slots'] = $slots;
762:   }
763: 
764:   private function getActiveGlobalBrandKit(bool $isPreview): ?BrandKit {
765:     $brand_kit_storage = $this->entityTypeManager->getStorage(BrandKit::ENTITY_TYPE_ID);
766:     \assert($brand_kit_storage instanceof ConfigEntityStorageInterface);
767:     $brand_kit = $brand_kit_storage->load(BrandKit::GLOBAL_ID);
768:     if (!$brand_kit instanceof BrandKit) {
769:       return NULL;
770:     }
771: 
772:     if (!$isPreview) {
773:       return $brand_kit;
774:     }
775: 
776:     $auto_save = $this->autoSaveManager->getAutoSaveEntity($brand_kit);
777:     if (!$auto_save->isEmpty()) {
778:       \assert($auto_save->entity instanceof BrandKit);
779:       return $auto_save->entity;
780:     }
781: 
782:     return $brand_kit;
783:   }
784: 
785:   /**
786:    * @param \Drupal\canvas\Entity\BrandKit $brand_kit
787:    *
788:    * @return list<array{
789:    *   rel: string,
790:    *   as: string,
791:    *   type: string,
792:    *   href: string,
793:    *   crossorigin: string
794:    *   }>
795:    */
796:   private function getFontPreloadLinks(BrandKit $brand_kit): array {
797:     $links = [];
798:     foreach ($brand_kit->getFonts() as $font) {
799:       $href = $this->fileUrlGenerator->generateString($font['uri']);
800:       $links[$href] = [
801:         'rel' => 'preload',
802:         'as' => 'font',
803:         'type' => self::getFontMimeType($font['format']),
804:         'href' => $href,
805:         'crossorigin' => 'anonymous',
806:       ];
807:     }
808: 
809:     return array_values($links);
[Output truncated. Continue reading with offset: 810]

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/tests/src/Kernel/Element/AstroIslandTest.php",
  "offset": 180,
  "limit": 120
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/tests/src/Kernel/Element/AstroIslandTest.php, lines 180-281
180:     self::assertCount(1, $element);
181:     self::assertNotNull($element->attr('uid'));
182:     self::assertJsonStringEqualsJsonString('{}', $element->attr('props') ?? '');
183:     self::assertCount(0, $element->filter('template[data-astro-template]'));
184:     self::assertJsonStringEqualsJsonString(Json::encode([
185:       'name' => $component->label(),
186:       'value' => 'preact',
187:     ]), $element->attr('opts') ?? '');
188:   }
189: 
190:   /**
191:    * Ensure no library is created or attached if no CSS is present.
192:    */
193:   public function testEmptyCss(): void {
194:     $component = JavaScriptComponent::create([
195:       'machineName' => $this->randomMachineName(),
196:       'name' => $this->getRandomGenerator()->sentences(5),
197:       'status' => TRUE,
198:       'props' => [],
199:       'slots' => [],
200:       'js' => ['original' => '', 'compiled' => ''],
201:       'css' => [
202:         'original' => '',
203:         // Whitespace only CSS should be ignored.
204:         'compiled' => "\n  \n",
205:       ],
206:       'dataDependencies' => [],
207:     ]);
208:     $component->save();
209: 
210:     $discovery = DeprecationHelper::backwardsCompatibleCall(
211:       \Drupal::VERSION,
212:       '11.1',
213:       fn () => \Drupal::service(LibraryDiscoveryInterface::class),
214:       // @phpstan-ignore-next-line
215:       fn () => \Drupal::service('library.discovery.collector'),
216:     );
217:     \assert($discovery instanceof CacheCollectorInterface);
218:     self::assertArrayHasKey('astro_island.' . $component->id(), $discovery->get('canvas'));
219: 
220:     $island = [
221:       '#type' => AstroIsland::PLUGIN_ID,
222:       '#component_url' => '/lorem/ipsum.js',
223:       '#name' => 'placeholder',
224:     ];
225:     $this->crawlerForRenderArray($island);
226:     self::assertSame([
227:       'canvas/astro.hydration',
228:     ], $island['#attached']['library']);
229:   }
230: 
231:   /**
232:    * Covers AstroIsland.
233:    */
234: 
235:   /**
236:    * Extra attributes, as an array or an Attribute object, reach the island.
237:    */
238:   public function testExtraAttributes(): void {
239:     foreach ([
240:       ['data-canvas-preview' => 'true'],
241:       new Attribute(['data-canvas-preview' => 'true']),
242:     ] as $attributes) {
243:       $island = [
244:         '#type' => 'astro_island',
245:         '#uuid' => 'island-attributes',
246:         '#name' => 'Attributes',
247:         '#component_url' => '/component.js',
248:         '#attributes' => $attributes,
249:       ];
250:       $crawler = $this->crawlerForRenderArray($island);
251:       $element = $crawler->filter('canvas-island');
252:       self::assertCount(1, $element);
253:       self::assertSame('true', $element->attr('data-canvas-preview'));
254:       self::assertSame('only', $element->attr('client'));
255:       // Extra attributes are merged after the island's own, so they close
256:       // the start tag; markup expectations rely on this order.
257:       self::assertMatchesRegularExpression(
258:         '/^<canvas-island [^>]*client="only"[^>]* data-canvas-preview="true">/',
259:         $element->outerHtml(),
260:       );
261:     }
262:   }
263: 
264:   public function testInvalidElement(): void {
265:     // Missing key.
266:     $island = [
267:       '#type' => AstroIsland::PLUGIN_ID,
268:     ];
269:     $crawler = $this->crawlerForRenderArray($island);
270:     self::assertEquals('You must pass a #component_url for an element of #type astro_island', $crawler->text());
271: 
272:     // No component name.
273:     $island = [
274:       '#type' => AstroIsland::PLUGIN_ID,
275:       '#component_url' => 'zero_sum',
276:     ];
277:     $crawler = $this->crawlerForRenderArray($island);
278:     self::assertEquals('You must pass a #name for an element of #type astro_island', $crawler->text());
279:   }
280: 
281: }

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/modules/canvas_ssr/tests/src/Kernel/RenderTrait.php",
  "offset": 1,
  "limit": 110
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/modules/canvas_ssr/tests/src/Kernel/RenderTrait.php, lines 1-110
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Drupal\Tests\canvas_ssr\Kernel;
6: 
7: use Drupal\canvas\Entity\JavaScriptComponent;
8: use Drupal\canvas\GlobalImports;
9: use Drupal\canvas_ssr\Renderer;
10: use Drupal\Core\Cache\CacheableMetadata;
11: use Drupal\Core\Render\RendererInterface;
12: use Symfony\Component\DependencyInjection\ContainerInterface;
13: 
14: /**
15:  * Renders a component through the astro_island element, as a page does.
16:  *
17:  * @see \Drupal\Tests\canvas_ssr\Kernel\ComponentFixtureTrait
18:  */
19: trait RenderTrait {
20: 
21:   /**
22:    * The attribute on an island that fell back to CSR.
23:    */
24:   protected const CLIENT_ONLY_ATTRIBUTE = 'client="only"';
25: 
26:   /**
27:    * Renders a component.
28:    *
29:    * @param \Drupal\canvas\Entity\JavaScriptComponent $component
30:    *   The component.
31:    * @param array<string, mixed> $props
32:    *   The island's props.
33:    * @param array<string, mixed> $slots
34:    *   The island's slots.
35:    * @param string|null $uuid
36:    *   The island's UUID.
37:    * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
38:    *   Set to the island's bubbled cacheability.
39:    * @param string $framework
40:    *   The island's framework.
41:    * @param bool $preview
42:    *   Whether this is a Canvas preview, where drafts are rendered.
43:    * @param array<string, mixed>|null $import_maps
44:    *   The island's import map. NULL for the one Canvas builds.
45:    *
46:    * @param-out \Drupal\Core\Cache\CacheableMetadata $cacheability
47:    *
48:    * @return string
49:    *   The HTML.
50:    */
51:   protected function renderComponent(
52:     JavaScriptComponent $component,
53:     array $props = [],
54:     array $slots = [],
55:     ?string $uuid = NULL,
56:     ?CacheableMetadata &$cacheability = NULL,
57:     string $framework = 'preact',
58:     bool $preview = FALSE,
59:     ?array $import_maps = NULL,
60:   ): string {
61:     $global_imports = $this->container->get(GlobalImports::class);
62:     \assert($global_imports instanceof GlobalImports);
63: 
64:     $build = [
65:       '#type' => 'astro_island',
66:       '#uuid' => $uuid,
67:       '#name' => (string) $component->label(),
68:       '#machine_name' => $component->id(),
69:       '#component_url' => '/canvas/api/v0/auto-saves/js/js_component/' . $component->id(),
70:       '#props' => $props,
71:       '#slots' => $slots,
72:       '#framework' => $framework,
73:       '#preview' => $preview,
74:       // As JsComponent::renderComponent() does.
75:       '#import_maps' => $import_maps ?? $global_imports->getImportMap(),
76:     ];
77: 
78:     $renderer = $this->container->get('renderer');
79:     \assert($renderer instanceof RendererInterface);
80:     $output = (string) $renderer->renderInIsolation($build);
81:     $cacheability = CacheableMetadata::createFromRenderArray($build);
82:     return $output;
83:   }
84: 
85:   /**
86:    * Returns the SSR renderer, to render an island without the element.
87:    *
88:    * @param \Symfony\Component\DependencyInjection\ContainerInterface|null $container
89:    *   The container to take it from. NULL for the test's.
90:    *
91:    * @return \Drupal\canvas_ssr\Renderer
92:    *   The renderer.
93:    */
94:   protected function ssrRenderer(?ContainerInterface $container = NULL): Renderer {
95:     $renderer = ($container ?? $this->container)->get(Renderer::class);
96:     \assert($renderer instanceof Renderer);
97: 
98:     return $renderer;
99:   }
100: 
101:   /**
102:    * Returns the component's markup from a render's output.
103:    *
104:    * A hydrated island's wrapper and scripts are stripped. A static island
105:    * renders plain markup.
106:    */
107:   protected function extractSsrMarkup(string $output): string {
108:     if (\preg_match('/<canvas-island\b[^>]*>(.*?)<\/canvas-island>/s', $output, $match) === 1) {
109:       $inner = \preg_replace('/<script type="module"[^>]*><\/script>/', '', $match[1]);
110:       \assert(\is_string($inner));
[Output truncated. Continue reading with offset: 111]

---

## Assistant

_Thinking:_

I need understand better high-level API not raw astro island. `ComponentSourceInterface::renderComponent` public method. Perhaps `canvas.component_source` plugin manager. Should read beginning JsComponent class and ComponentSourceInterface. Search `renderComponent(` in interface and callers.

**Tool: grep**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src",
  "pattern": "function renderComponent\\(",
  "include": "*.php",
  "limit": 30
}
```

Found 7 matches
/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Element/RenderSafeComponentContainer.php:
  Line 62:   public function renderComponent(array $element): array {


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/ComponentSource/ComponentSourceInterface.php:
  Line 138:   public function renderComponent(array $inputs, array $slot_definitions, string $componentUuid, bool $isPreview): array;


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/SingleDirectoryComponent.php:
  Line 150:   public function renderComponent(array $inputs, array $slot_definitions, string $componentUuid, bool $isPreview = FALSE): array {


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/Marker.php:
  Line 99:   public function renderComponent(array $inputs, array $slot_definitions, string $componentUuid, bool $isPreview): array {


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/JsComponent.php:
  Line 551:   public function renderComponent(array $inputs, array $slot_definitions, string $componentUuid, bool $isPreview = FALSE): array {


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/BlockComponent.php:
  Line 185:   public function renderComponent(array $inputs, array $slot_definitions, string $componentUuid, bool $isPreview = FALSE): array {


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/Fallback.php:
  Line 61:   public function renderComponent(array $inputs, array $slot_definitions, string $componentUuid, bool $isPreview): array {


**Tool: grep**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas",
  "pattern": "->renderComponent\\(",
  "include": "*.php",
  "limit": 80
}
```

Found 80 matches
/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/modules/canvas_ssr/tests/src/Kernel/RendererTest.php:
  Line 133:           self::assertSame('', \trim($this->renderComponent($root)), "Returning $value.");

  Line 150:           $output = $this->renderComponent($root);

  Line 168:         self::assertSame('<div>hello<span>child</span></div>', \trim($this->renderComponent($root)));

  Line 188:         $output = $this->renderComponent($root, cacheability: $cacheability);

  Line 219:         $output = $this->renderComponent($component);

  Line 246:         $first = $this->extractSsrMarkup($this->renderComponent($root));

  Line 247:         $second = $this->extractSsrMarkup($this->renderComponent($root));

  Line 263:         self::assertSame('<div>A</div>', $this->extractSsrMarkup($this->renderComponent($a)));

  Line 264:         self::assertSame('<div>B</div>', $this->extractSsrMarkup($this->renderComponent($b)));

  Line 265:         self::assertSame('<div>A</div>', $this->extractSsrMarkup($this->renderComponent($a)));

  Line 266:         self::assertSame('<div>B</div>', $this->extractSsrMarkup($this->renderComponent($b)));

  Line 286:           $this->extractSsrMarkup($this->renderComponent($root)),

  Line 294:           $this->extractSsrMarkup($this->renderComponent($root)),

  Line 309:         $output = $this->renderComponent($root, cacheability: $cacheability);

  Line 325:         $output = $this->renderComponent($root, cacheability: $cacheability);

  Line 330:         self::assertSame('<div>survivor</div>', $this->extractSsrMarkup($this->renderComponent($root)));

  Line 344:         $this->renderComponent($thrower);

  Line 345:         $this->assertRenderedClientOnly($this->renderComponent($thrower));

  Line 348:         self::assertSame('<div>after</div>', $this->extractSsrMarkup($this->renderComponent($after)));

  Line 362:         self::assertSame('<div>first</div>', $this->extractSsrMarkup($this->renderComponent($first)));

  Line 366:         $output = $this->renderComponent($second, cacheability: $cacheability);

  Line 387:         self::assertSame('<div>first</div>', $this->extractSsrMarkup($this->renderComponent($first)));

  Line 392:         $output = $this->renderComponent($second, cacheability: $cacheability);

  Line 410:         $output = $this->renderComponent($only, cacheability: $cacheability);

  Line 419:         $this->assertRenderedClientOnly($this->renderComponent($only));

  Line 438:         self::assertSame('<div>kept</div>', $this->extractSsrMarkup($this->renderComponent($root)));

  Line 442:           $output = $this->renderComponent($failing, cacheability: $cacheability);

  Line 449:         self::assertSame('<div>kept</div>', $this->extractSsrMarkup($this->renderComponent($root)));

  Line 461:         $output = $this->renderComponent($root, cacheability: $cacheability);

  Line 507:         self::assertSame('<div><p>b</p></div>', $this->extractSsrMarkup($this->renderComponent($a)));

  Line 534:         $output = $this->renderComponent($root, cacheability: $cacheability);

  Line 556:         $this->assertRenderedClientOnly($this->renderComponent($root));

  Line 561:         $this->assertRenderedClientOnly($this->renderComponent($this->throwingComponent()));

  Line 569:         $this->assertRenderedClientOnly($this->renderComponent($this->throwingOnEvaluateComponent()));

  Line 579:         $this->assertRenderedClientOnly($this->renderComponent($root));

  Line 589:         $output = $this->renderComponent($root, cacheability: $cacheability);

  Line 607:           $output = $this->renderComponent($root, cacheability: $cacheability);

  Line 625:         $output = $this->renderComponent($root, framework: 'svelte');

  Line 640:         $this->assertRenderedClientOnly($this->renderComponent($this->throwingComponent()));

  Line 644:           $this->normalizeIslandHtml($this->renderComponent($safe_component)),

  Line 666:           $this->normalizeIslandHtml($this->renderComponent($root)),

  Line 696:           $this->normalizeIslandHtml($this->renderComponent($root)),

  Line 745:         $output = $this->renderComponent($component);

  Line 783:           $this->renderComponent($component),

  Line 816:         $output = $this->renderComponent($component, import_maps: $site_map);

  Line 828:           $this->renderComponent($component, import_maps: $site_map),

  Line 835:           $this->renderComponent($component, import_maps: []),

  Line 841:         $output = $this->renderComponent($component, cacheability: $cacheability);

  Line 895:     $build = $component->getComponentSource()->renderComponent([], [], $this->container->get('uuid')->generate(), FALSE);


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/modules/canvas_ssr/tests/src/Kernel/RealmSetupTest.php:
  Line 93:         self::assertStringContainsString('client="only"', $this->renderComponent($patcher));

  Line 219:         self::assertStringContainsString('client="only"', $this->renderComponent($writer));

  Line 225:         self::assertStringContainsString('client="only"', $this->renderComponent($replacer));

  Line 233:         self::assertStringContainsString('client="only"', $this->renderComponent($patcher));

  Line 261:           self::assertStringContainsString('client="only"', $this->renderComponent($preventer));

  Line 276:           self::assertStringContainsString('client="only"', $this->renderComponent($changer));

  Line 289:         self::assertStringContainsString('client="only"', $this->renderComponent($deep));

  Line 308:         self::assertStringContainsString('client="only"', $this->renderComponent($untamed));

  Line 313:         self::assertStringContainsString('client="only"', $this->renderComponent($changer));

  Line 316:         self::assertStringContainsString('client="only"', $this->renderComponent($untamed));

  Line 326:         self::assertStringContainsString('client="only"', $this->renderComponent($changer));

  Line 332:         self::assertStringContainsString('client="only"', $this->renderComponent($reacher));

  Line 340:         self::assertStringContainsString('client="only"', $this->renderComponent($reacher));

  Line 375:           self::assertStringContainsString('client="only"', $this->renderComponent($namer), $name);

  Line 384:         self::assertStringContainsString('client="only"', $this->renderComponent($importer));

  Line 411:         self::assertStringContainsString('client="only"', $this->renderComponent($freezer));

  Line 440:           self::assertStringContainsString('client="only"', $this->renderComponent($freezer));

  Line 457:         $this->renderComponent($hooker);

  Line 476:         self::assertStringContainsString('client="only"', $this->renderComponent($page_importer));

  Line 483:         self::assertStringContainsString('client="only"', $this->renderComponent($reader));

  Line 582:           $output = $this->renderComponent($changer, cacheability: $cacheability);

  Line 608:         self::assertStringContainsString('client="only"', $this->renderComponent($early));

  Line 616:         self::assertStringContainsString('client="only"', $this->renderComponent($importer));

  Line 629:         self::assertStringContainsString('client="only"', $this->renderComponent($early));

  Line 653:           $output = $this->renderComponent($island, cacheability: $cacheability);

  Line 669:         self::assertStringContainsString('client="only"', $this->renderComponent($long));

  Line 681:         self::assertStringContainsString('client="only"', $this->renderComponent($culprit));

  Line 692:         self::assertStringContainsString('client="only"', $this->renderComponent($culprit));

  Line 693:         $output = $this->renderComponent($user, cacheability: $cacheability);

  Line 706:         self::assertStringContainsString('client="only"', $this->renderComponent($root));

  Line 728:         self::assertStringContainsString('client="only"', $this->renderComponent($failing));


(Results are truncated: showing first 80 results. Consider using a more specific path or pattern.)

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/JsComponent.php",
  "offset": 1,
  "limit": 180
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/JsComponent.php, lines 1-180
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Drupal\canvas\Plugin\Canvas\ComponentSource;
6: 
7: use Drupal\canvas\Attribute\ComponentSource;
8: use Drupal\canvas\AutoSave\AutoSaveManager;
9: use Drupal\canvas\AutoSaveEntity;
10: use Drupal\canvas\CodeComponentDataProvider;
11: use Drupal\canvas\ComponentSource\UrlRewriteInterface;
12: use Drupal\canvas\Entity\AssetLibrary;
13: use Drupal\canvas\Entity\BrandKit;
14: use Drupal\canvas\Entity\Component;
15: use Drupal\canvas\Entity\JavaScriptComponent;
16: use Drupal\canvas\GlobalImports;
17: use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem;
18: use Drupal\canvas\PropExpressions\StructuredData\EntityFieldBasedPropExpressionInterface;
19: use Drupal\canvas\PropExpressions\StructuredData\EvaluationResult;
20: use Drupal\canvas\PropExpressions\StructuredData\Evaluator;
21: use Drupal\canvas\PropExpressions\StructuredData\FieldObjectPropsExpression;
22: use Drupal\canvas\PropExpressions\StructuredData\FieldPropExpression;
23: use Drupal\canvas\PropExpressions\StructuredData\NegotiatedLanguage;
24: use Drupal\canvas\PropExpressions\StructuredData\ReferencedBundleSpecificBranches;
25: use Drupal\canvas\PropExpressions\StructuredData\ReferenceFieldPropExpression;
26: use Drupal\canvas\PropExpressions\StructuredData\StructuredDataPropExpression;
27: use Drupal\canvas\Render\ImportMapResponseAttachmentsProcessor;
28: use Drupal\Component\Assertion\Inspector;
29: use Drupal\Core\Cache\CacheableMetadata;
30: use Drupal\Core\Config\ConfigFactoryInterface;
31: use Drupal\Core\Config\Entity\ConfigEntityStorageInterface;
32: use Drupal\Core\Entity\EntityInterface;
33: use Drupal\Core\Entity\EntityTypeManagerInterface;
34: use Drupal\Core\Entity\FieldableEntityInterface;
35: use Drupal\Core\Extension\ExtensionPathResolver;
36: use Drupal\Core\File\FileUrlGeneratorInterface;
37: use Drupal\Core\GeneratedUrl;
38: use Drupal\Core\Plugin\Component as ComponentPlugin;
39: use Drupal\Core\Render\BubbleableMetadata;
40: use Drupal\Core\Render\Component\Exception\ComponentNotFoundException;
41: use Drupal\Core\StringTranslation\TranslatableMarkup;
42: use Drupal\Core\Url;
43: use Symfony\Component\DependencyInjection\ContainerInterface;
44: 
45: /**
46:  * Component source based on Canvas JavaScript Component config entities.
47:  */
48: #[ComponentSource(
49:   id: self::SOURCE_PLUGIN_ID,
50:   label: new TranslatableMarkup('Code Components'),
51:   supportsImplicitInputs: FALSE,
52:   discovery: JsComponentDiscovery::class,
53:   updater: JsonSchemaPropsComponentInstanceUpdater::class,
54:   inputs_config_schema_generator: JsonSchemaPropsComponentInstanceInputsConfigSchemaGenerator::class,
55:   // @see \Drupal\canvas\EntityHandlers\JavascriptComponentStorage::doPostSave()
56:   discoveryCacheTags: ['config:js_component_list'],
57: )]
58: final class JsComponent extends JsonSchemaPropsComponentSourceBase implements UrlRewriteInterface {
59: 
60:   public const SOURCE_PLUGIN_ID = 'js';
61: 
62:   /**
63:    * Render-array metadata used to describe an external component.
64:    *
65:    * Without a fallback implementation, or while a headless frontend is
66:    * configured, the component renders as empty markup in Drupal. Consumers
67:    * that serialize component trees can use this metadata to preserve its
68:    * structure.
69:    *
70:    * @see \Drupal\canvas_headless\CanvasContentSerializer
71:    */
72:   public const EXTERNAL_RENDER_METADATA = '#canvas_external_component';
73: 
74:   public const EXAMPLE_VIDEO_HORIZONTAL = '/ui/assets/videos/mountain_wide.mp4';
75:   public const EXAMPLE_VIDEO_VERTICAL = '/ui/assets/videos/bird_vertical.mp4';
76:   public const EXAMPLE_DOCUMENT = '/ui/assets/documents/sample.pdf';
77: 
78:   /**
79:    * The root-relative example URLs that ship with the module.
80:    *
81:    * Only these exact strings are accepted as relative example URLs; every
82:    * other example URL must be fully qualified.
83:    *
84:    * @see self::validateExampleUrl()
85:    * @see self::rewriteExampleUrl()
86:    */
87:   public const EXAMPLE_URL_ALLOW_LIST = [
88:     self::EXAMPLE_VIDEO_HORIZONTAL,
89:     self::EXAMPLE_VIDEO_VERTICAL,
90:     self::EXAMPLE_DOCUMENT,
91:   ];
92: 
93:   protected ExtensionPathResolver $extensionPathResolver;
94:   protected AutoSaveManager $autoSaveManager;
95:   protected FileUrlGeneratorInterface $fileUrlGenerator;
96:   protected ?JavaScriptComponent $jsComponent = NULL;
97:   protected GlobalImports $globalImports;
98:   protected EntityTypeManagerInterface $entityTypeManager;
99:   protected CodeComponentDataProvider $codeComponentDataProvider;
100:   protected ConfigFactoryInterface $configFactory;
101: 
102:   public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
103:     $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
104:     $instance->extensionPathResolver = $container->get(ExtensionPathResolver::class);
105:     $instance->autoSaveManager = $container->get(AutoSaveManager::class);
106:     $instance->fileUrlGenerator = $container->get(FileUrlGeneratorInterface::class);
107:     $instance->globalImports = $container->get(GlobalImports::class);
108:     $instance->entityTypeManager = $container->get(EntityTypeManagerInterface::class);
109:     $instance->codeComponentDataProvider = $container->get(CodeComponentDataProvider::class);
110:     $instance->configFactory = $container->get(ConfigFactoryInterface::class);
111:     return $instance;
112:   }
113: 
114:   /**
115:    * {@inheritdoc}
116:    */
117:   public function isBroken(): bool {
118:     // Code components are powered by config entities. Config entities'
119:     // dependencies SHOULD make breaking such components impossible. But it is
120:     // possible to bypass both `delete` access checks and config system
121:     // integrity checks, so perform the necessary confirmation.
122:     $js_component_storage = $this->entityTypeManager->getStorage(JavaScriptComponent::ENTITY_TYPE_ID);
123:     \assert($js_component_storage instanceof ConfigEntityStorageInterface);
124:     return $js_component_storage->load($this->getSourceSpecificComponentId()) === NULL;
125:   }
126: 
127:   /**
128:    * {@inheritdoc}
129:    */
130:   protected function getComponentPlugin(): ComponentPlugin {
131:     if ($this->componentPlugin === NULL) {
132:       // Statically cache the loaded plugin.
133:       $this->componentPlugin = JsComponentDiscovery::buildEphemeralSdcPluginInstance($this->getJavaScriptComponent(), $this->configuration['prop_field_definitions']);
134:     }
135:     return $this->componentPlugin;
136:   }
137: 
138:   /**
139:    * {@inheritdoc}
140:    */
141:   public function defaultConfiguration(): array {
142:     return parent::defaultConfiguration() + [
143:       'local_source_id' => NULL,
144:     ];
145:   }
146: 
147:   /**
148:    * {@inheritdoc}
149:    */
150:   public function getReferencedPluginClass(): ?string {
151:     // This component source doesn't use plugin classes.
152:     return NULL;
153:   }
154: 
155:   /**
156:    * {@inheritdoc}
157:    */
158:   public function getJavaScriptComponent(): JavaScriptComponent {
159:     if ($this->jsComponent === NULL) {
160:       $js_component_storage = $this->entityTypeManager->getStorage(JavaScriptComponent::ENTITY_TYPE_ID);
161:       \assert($js_component_storage instanceof ConfigEntityStorageInterface);
162:       $id = $this->getSourceSpecificComponentId();
163:       $js_component = $js_component_storage->load($id);
164:       if (!$js_component instanceof JavaScriptComponent) {
165:         throw new ComponentNotFoundException(\sprintf('The JavaScript Component with ID `%s` does not exist.', $id));
166:       }
167:       $this->jsComponent = $js_component;
168:     }
169:     return $this->jsComponent;
170:   }
171: 
172:   /**
173:    * {@inheritdoc}
174:    */
175:   public function calculateDependencies(): array {
176:     $dependencies = parent::calculateDependencies();
177:     // @todo Add the global asset library in https://www.drupal.org/project/canvas/issues/3499933.
178:     $dependencies['config'][] = $this->getJavaScriptComponent()->getConfigDependencyName();
179:     return $dependencies;
180:   }
[Output truncated. Continue reading with offset: 181]

**Tool: glob**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk",
  "pattern": "web/modules/contrib/canvas/src/ComponentSource*.php"
}
```

No files found

**Tool: glob**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk",
  "pattern": "web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSourceInterface.php"
}
```

No files found

---

## Assistant

_Thinking:_

Interface path `src/ComponentSource/ComponentSourceInterface.php`. Read. Also Component entity method `getComponentSource`, discovery service from component config entity. User likely wants code snippet simple:
```
$component = \Drupal\canvas\Entity\JavaScriptComponent::load('my_component');
$build = $component->getComponentSource()->renderComponent(
 [JsComponent::EXPLICIT_INPUT_NAME => ['title' => '...']],
 ['default' => [...]],
 \Drupal::service('uuid')->generate(),
 FALSE
);
```
Should have exact input key. `EXPLICIT_INPUT_NAME` likely 'explicit'. Should inspect interface docs and base.

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/ComponentSource/ComponentSourceInterface.php",
  "offset": 1,
  "limit": 190
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/ComponentSource/ComponentSourceInterface.php, lines 1-190
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Drupal\canvas\ComponentSource;
6: 
7: use Drupal\canvas\Entity\Component;
8: use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem;
9: use Drupal\Component\Plugin\ConfigurableInterface;
10: use Drupal\Component\Plugin\DependentPluginInterface;
11: use Drupal\Component\Plugin\DerivativeInspectionInterface;
12: use Drupal\Component\Plugin\PluginInspectionInterface;
13: use Drupal\Core\Entity\EntityInterface;
14: use Drupal\Core\Entity\FieldableEntityInterface;
15: use Drupal\Core\Form\FormStateInterface;
16: use Drupal\Core\Plugin\ContextAwarePluginInterface;
17: use Drupal\Core\StringTranslation\TranslatableMarkup;
18: use Symfony\Component\Validator\ConstraintViolationListInterface;
19: 
20: /**
21:  * @internal
22:  *
23:  * Defines an interface for component source plugins.
24:  *
25:  * A Component is a config entity created by a site builder that allows
26:  * placement of that component in Drupal Canvas.
27:  *
28:  * Each Component config entity is handled by a component source. For example
29:  * there might be:
30:  * - an SDC component source — which renders a single-directory component and
31:  *   needs values for each required SDC prop
32:  * - a block plugin component source — which renders the a block and needs
33:  *   settings for the block plugin
34:  *
35:  * Not all component sources support slots. A source that supports slots should
36:  * implement \Drupal\canvas\ComponentSource\ComponentSourceWithSlotsInterface.
37:  *
38:  * This interface handles all component instance concerns besides updating. Some
39:  * concerns are optional, and have explicit handlers:
40:  * - discovery: a ComponentCandidatesDiscoveryInterface — handles discovering
41:  *   components in this source
42:  * - updater: a ComponentInstanceUpdaterInterface — handles updating existing
43:  *   component instances to the active (aka latest) version of the Component
44:  *   config entity
45:  * - inputs_config_schema_generator: a
46:  *   ComponentInstanceInputsConfigSchemaGeneratorInterface — handles generating
47:  *   a config schema for component instances, which enables both predictable
48:  *   config exports and (config) translation support for component instances'
49:  *   inputs. The default/fallback implementation is able to provide predictable
50:  *   config exports for any component source plugin automatically. Automatic
51:  *   translation support is impossible, because that requires both understanding
52:  *   how that source stores its explicit inputs and generating an editing UX,
53:  *   which may require a custom Configuration Translation `form_element_class`.
54:  *
55:  * @see \Drupal\canvas\Attribute\ComponentSource
56:  * @see \Drupal\canvas\ComponentSource\ComponentSourceBase
57:  * @see \Drupal\canvas\ComponentSource\ComponentSourceManager
58:  * @see \Drupal\canvas\ComponentSource\ComponentSourceWithSlotsInterface
59:  * @see \Drupal\canvas\ComponentSource\ComponentCandidatesDiscoveryInterface
60:  * @see \Drupal\canvas\ComponentSource\ComponentInstanceUpdaterInterface
61:  * @see \Drupal\canvas\ComponentSource\ComponentInstanceInputsConfigSchemaGeneratorInterface
62:  *
63:  * @phpstan-import-type PropSourceArray from \Drupal\canvas\PropSource\PropSourceBase
64:  * @phpstan-import-type SingleComponentInputArray from \Drupal\canvas\Plugin\DataType\ComponentInputs
65:  * @phpstan-import-type OptimizedExplicitInput from \Drupal\canvas\Plugin\DataType\ComponentInputs
66:  * @phpstan-import-type OptimizedSingleComponentInputArray from \Drupal\canvas\Plugin\DataType\ComponentInputs
67:  */
68: interface ComponentSourceInterface extends PluginInspectionInterface, DerivativeInspectionInterface, ConfigurableInterface, DependentPluginInterface, ContextAwarePluginInterface {
69: 
70:   /**
71:    * Whether the logic powering this component is broken.
72:    *
73:    * Typical example: a developer is developing an SDC, and while developing is
74:    * testing it in Canvas. They're even renaming the SDC. It'd be a terrible DX
75:    * if this caused the associated Component config entity to switch to the
76:    * fallback version.
77:    *
78:    * @see \Drupal\canvas\Entity\Component::getComponentSourcePluginId()
79:    *
80:    * @return bool
81:    */
82:   public function isBroken(): bool;
83: 
84:   public function determineDefaultFolder(): string;
85: 
86:   /**
87:    * Gets referenced plugin classes for this instance.
88:    *
89:    * This is used in validation to allow component tree items to limit the type
90:    * of plugins that can be referenced. For example, the main content block
91:    * can't be referenced by a content entity's component tree.
92:    *
93:    * @return class-string|null
94:    *   An FQCN of any plugin classes that this source plugin is referencing. For
95:    *   example a block source plugin might return the block plugin class it is
96:    *   referencing here.
97:    */
98:   public function getReferencedPluginClass(): ?string;
99: 
100:   /**
101:    * Gets the ID that this source knows to interpret.
102:    *
103:    * ⚠️ This is NOT to be confused with the Component config entity's ID!
104:    *
105:    * For example:
106:    * - `sdc.olivero.teaser` is the ID of a Component config entity
107:    * - that Component config entity uses the `sdc` ComponentSource plugin
108:    * - that Component config entity has its `source_local_id` property set to
109:    *   `olivero:teaser`
110:    * - `olivero:teaser` is the source-specific ID: only that ComponentSource
111:    *   plugin knows how to load it.
112:    *
113:    * @return string
114:    */
115:   public function getSourceSpecificComponentId(): string;
116: 
117:   /**
118:    * Gets a description of the component.
119:    *
120:    * @return \Drupal\Core\StringTranslation\TranslatableMarkup
121:    *   Description.
122:    */
123:   public function getComponentDescription(): TranslatableMarkup;
124: 
125:   /**
126:    * Renders a component for the given instance.
127:    *
128:    * @param array $inputs
129:    *   Component inputs — both implicit and explicit.
130:    * @param string $componentUuid
131:    *   Component UUID.
132:    * @param bool $isPreview
133:    *   TRUE if is preview.
134:    *
135:    * @return array
136:    *   Render array.
137:    */
138:   public function renderComponent(array $inputs, array $slot_definitions, string $componentUuid, bool $isPreview): array;
139: 
140:   public function generateVersionHash(): string;
141: 
142:   /**
143:    * Whether this component requires explicit input or not.
144:    */
145:   public function requiresExplicitInput(): bool;
146: 
147:   /**
148:    * Returns the default explicit input (prop sources) for this component.
149:    *
150:    * @param bool $only_required
151:    *   (Optional) If true, only required explicit inputs will be returned. False
152:    *   by default.
153:    *
154:    * @phpcs:ignore
155:    * @return SingleComponentInputArray
156:    *   An array of prop sources to use for the inputs of this component, keyed
157:    *   by input name.
158:    */
159:   public function getDefaultExplicitInput(bool $only_required = FALSE): array;
160: 
161:   /**
162:    * Retrieves the component instance's explicit (possibly empty) input.
163:    *
164:    * @param \Drupal\Core\Entity\FieldableEntityInterface|null $host_entity
165:    *   Host entity. Required when a component instance has inputs populated by
166:    *   EntityFieldPropSources AND the parent entity of $item is not the host
167:    *   entity to use during evaluation of the EntityFieldPropSources.
168:    *   (Typically: when this is a component instance in a ContentTemplate.)
169:    *
170:    * @todo Add ::getImplicitInput() in https://www.drupal.org/project/canvas/issues/3485502 — SDCs don't have implicit inputs, but Block plugins do: contexts
171:    */
172:   public function getExplicitInput(string $uuid, ComponentTreeItem $item, ?FieldableEntityInterface $host_entity = NULL): array;
173: 
174:   /**
175:    * Retrieves the resolved explicit input for this component instance.
176:    *
177:    * For component sources that wrap explicit input in a structured format
178:    * (e.g. with 'source' and 'resolved' keys), this returns only the resolved
179:    * values. For component sources that return flat values from
180:    * ::getExplicitInput(), this returns those values as-is.
181:    *
182:    * @param \Drupal\Core\Entity\FieldableEntityInterface|null $host_entity
183:    *   Host entity. Required when a component instance has inputs populated by
184:    *   EntityFieldPropSources AND the parent entity of $item is not the host
185:    *   entity to use during evaluation of the EntityFieldPropSources.
186:    *   (Typically: when this is a component instance in a ContentTemplate.)
187:    */
188:   public function getResolvedExplicitInput(string $uuid, ComponentTreeItem $item, ?FieldableEntityInterface $host_entity = NULL): array;
189: 
190:   /**
[Output truncated. Continue reading with offset: 191]

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/JsComponent.php",
  "offset": 520,
  "limit": 140
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/JsComponent.php, lines 520-659
520:    * @param \Drupal\canvas\PropExpressions\StructuredData\EvaluationResult $resolved_entities
521:    *   The resolved entities, wrapped in an EvaluationResult to carry the
522:    *   cacheability describing how these entities were loaded: an array with
523:    *   one entity per field item.
524:    * @param array<\Drupal\canvas\PropExpressions\StructuredData\StructuredDataPropExpressionInterface> $expressions
525:    *   The expressions, relative to each resolved entity.
526:    * @param \Drupal\canvas\PropExpressions\StructuredData\NegotiatedLanguage $language
527:    *   The language to resolve the referenced entities (and any entities they
528:    *   reference in turn) and read their field values in.
529:    *
530:    * @return \Drupal\canvas\PropExpressions\StructuredData\EvaluationResult
531:    *   The list of payload objects, wrapped in an EvaluationResult that carries
532:    *   the cacheability of every traversed entity.
533:    *
534:    * @see ::getExplicitInput()
535:    * @see ::buildReferencePayload()
536:    */
537:   private static function buildReferenceListPayload(EvaluationResult $resolved_entities, array $expressions, NegotiatedLanguage $language): EvaluationResult {
538:     \assert(\is_array($resolved_entities->value));
539:     // A deleted entity is NULL in the array: omit it, and reindex so that the
540:     // list is a JSON array, not a JSON object.
541:     $payloads = \array_map(
542:       fn (mixed $resolved_entity): EvaluationResult => self::buildReferencePayload(new EvaluationResult($resolved_entity), $expressions, $language),
543:       \array_values(\array_filter($resolved_entities->value)),
544:     );
545:     return new EvaluationResult($payloads, $resolved_entities);
546:   }
547: 
548:   /**
549:    * {@inheritdoc}
550:    */
551:   public function renderComponent(array $inputs, array $slot_definitions, string $componentUuid, bool $isPreview = FALSE): array {
552:     $component = $this->getJavaScriptComponent();
553:     $headless_settings = NULL;
554: 
555:     // Fetch the prop schemas early so color props can be resolved to rich
556:     // objects by getResolvedPropsAndBubbleableMetadata().
557:     // @todo Address in
558:     //   https://git.drupalcode.org/project/canvas/-/work_items/3591956.
559:     $prop_schemas = $this->getMetadata()->schema['properties'] ?? [];
560: 
561:     if ($component->isExternal()) {
562:       $headless_settings = $this->configFactory->get('canvas_headless.settings');
563:       $frontends = $headless_settings->get('frontends');
564:       $has_configured_frontend = \is_array($frontends) && $frontends !== [];
565: 
566:       if (!$component->hasFallbackImplementation() || $has_configured_frontend) {
567:         // The configured external application owns the implementation: it
568:         // renders external components itself, from its own codebase. Drupal
569:         // renders them as nothing — in previews and on live pages alike.
570:         // Expose their identity and resolved props as render-array metadata so
571:         // serializers can represent the app-owned component.
572:         [$props, $props_bubbleable_metadata] = self::getResolvedPropsAndBubbleableMetadata(
573:           \array_intersect_key(
574:             $inputs[self::EXPLICIT_INPUT_NAME] ?? [],
575:             $component->getProps() ?? [],
576:           ),
577:           $prop_schemas,
578:         );
579:         $build = [
580:           '#markup' => '',
581:           self::EXTERNAL_RENDER_METADATA => [
582:             'component_id' => self::componentIdFromJavascriptComponentId($component->id()),
583:             'component_uuid' => $componentUuid,
584:             'props' => $props,
585:           ],
586:         ];
587:         $cacheability = CacheableMetadata::createFromObject($component)
588:           ->addCacheableDependency($headless_settings)
589:           ->addCacheableDependency($props_bubbleable_metadata);
590:         // The external application reads the translations of the strings its
591:         // implementation passes to `t()` and `formatPlural()` from the page's
592:         // Canvas context, like Drupal-rendered code components.
593:         $translations = $this->codeComponentDataProvider->getCanvasDataTranslationsV0([$component], $cacheability);
594:         if ($translations !== []) {
595:           $build['#attached']['drupalSettings'][CodeComponentDataProvider::CANVAS_DATA_KEY] = $translations;
596:         }
597:         $cacheability->applyTo($build);
598:         return $build;
599:       }
600:     }
601: 
602:     // Rendering will validate the props against the version that is published,
603:     // but on preview the auto-saved version will be used for those components
604:     // whose implementation lives in config entities (e.g. for JS Components,
605:     // but not SDCs). This means that required props might be mismatched, so we
606:     // need to ensure there are explicit inputs for the set of props that are
607:     // required in any of those.
608:     if ($isPreview) {
609:       $published_required_props = $this->getDefaultExplicitInput(only_required: TRUE);
610:       \assert(Inspector::assertAllHaveKey($published_required_props, 'value'));
611:       $published_required_props = \array_map(fn(array $prop_source) => new EvaluationResult($prop_source['value']), $published_required_props);
612:       [$published_required_props, $published_required_props_bubbleable_metadata] = self::getResolvedPropsAndBubbleableMetadata(\array_intersect_key($inputs[self::EXPLICIT_INPUT_NAME] ?? [], $published_required_props), $prop_schemas);
613:     }
614: 
615:     $autoSave = $this->loadAutoSaveEntity($component, $isPreview);
616:     $component_url = $component->getComponentUrl($this->fileUrlGenerator, $isPreview);
617: 
618:     $build = [];
619:     $base_path = \base_path();
620:     $build['#attached']['library'][] = $component->getAssetLibrary($isPreview);
621: 
622:     $canvas_path = $this->extensionPathResolver->getPath('module', 'canvas');
623:     // Build base import map.
624:     $import_maps = $this->globalImports->getImportMap();
625:     // For scoped dependencies we don't need cache-busting query strings, as
626:     // those are already busted by its content-dependent filename: when the
627:     // code component changes, so does the filename.
628:     // @see \Drupal\canvas\Entity\CanvasAssetLibraryTrait::getJsPath()
629:     $scoped_map = $this->getScopedDependencies($component, $autoSave, $isPreview);
630:     $import_maps[ImportMapResponseAttachmentsProcessor::SCOPED_IMPORTS] = \array_merge($import_maps[ImportMapResponseAttachmentsProcessor::SCOPED_IMPORTS], $scoped_map);
631: 
632:     $dependencies = $this->getDependencyComponents($component, $autoSave, $isPreview);
633:     $build['#attached']['library'] = \array_merge($build['#attached']['library'], \array_values(\array_map(
634:       static fn(JavaScriptComponent $dependency): string => $dependency->getAssetLibrary($isPreview),
635:       $dependencies,
636:     )));
637: 
638:     if (\count($build['#attached']['library']) === 0) {
639:       unset($build['#attached']['library']);
640:     }
641: 
642:     $global_brand_kit = $this->getActiveGlobalBrandKit($isPreview);
643:     // Resource hints.
644:     $resource_hints = [
645:       'preact/signals' => \sprintf('%s%s/packages/astro-hydration/dist/signals.module.js', $base_path, $canvas_path),
646:       '@/lib/preload-helper' => \sprintf('%s%s/packages/astro-hydration/dist/preload-helper.js', $base_path, $canvas_path),
647:     ];
648:     foreach ($resource_hints as $url) {
649:       $build['#attached']['html_head_link'][] = [
650:         [
651:           'rel' => 'modulepreload',
652:           'fetchpriority' => 'high',
653:           'href' => $url . '?' . $this->globalImports->getQueryString(),
654:         ],
655:       ];
656:     }
657:     if ($global_brand_kit instanceof BrandKit) {
658:       foreach ($this->getFontPreloadLinks($global_brand_kit) as $font_preload) {
659:         $build['#attached']['html_head_link'][] = [
[Output truncated. Continue reading with offset: 660]

**Tool: grep**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src",
  "pattern": "EXPLICIT_INPUT_NAME",
  "include": "*.php",
  "limit": 50
}
```

Found 21 matches
/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Entity/JavaScriptComponent.php:
  Line 324:       JsComponent::EXPLICIT_INPUT_NAME => \array_map(

  Line 337:         if (!isset($inputs[JsComponent::EXPLICIT_INPUT_NAME][$prop_name])) {

  Line 339:           $inputs[JsComponent::EXPLICIT_INPUT_NAME][$prop_name] = new EvaluationResult($prop_source['value']);


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/SingleDirectoryComponent.php:
  Line 163:     [$props, $props_bubbleable_metadata] = $this->getResolvedPropsAndBubbleableMetadata($inputs[self::EXPLICIT_INPUT_NAME] ?? [], $prop_schemas);


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/BlockComponent.php:
  Line 79:   public const EXPLICIT_INPUT_NAME = 'settings';

  Line 222:     foreach ($inputs[self::EXPLICIT_INPUT_NAME] ?? [] as $key => $value) {

  Line 327:     \assert(\array_key_exists(self::EXPLICIT_INPUT_NAME, $hydrated_inputs));

  Line 328:     return $hydrated_inputs[self::EXPLICIT_INPUT_NAME];

  Line 351:     return [self::EXPLICIT_INPUT_NAME => $explicit_input];


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/JsComponent.php:
  Line 574:             $inputs[self::EXPLICIT_INPUT_NAME] ?? [],

  Line 612:       [$published_required_props, $published_required_props_bubbleable_metadata] = self::getResolvedPropsAndBubbleableMetadata(\array_intersect_key($inputs[self::EXPLICIT_INPUT_NAME] ?? [], $published_required_props), $prop_schemas);

  Line 683:     [$props, $props_bubbleable_metadata] = self::getResolvedPropsAndBubbleableMetadata(\array_intersect_key($inputs[self::EXPLICIT_INPUT_NAME] ?? [], $valid_props), $prop_schemas);


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Plugin/Canvas/ComponentSource/JsonSchemaPropsComponentSourceBase.php:
  Line 96:   public const EXPLICIT_INPUT_NAME = 'props';

  Line 422:     \assert(\array_key_exists(self::EXPLICIT_INPUT_NAME, $hydrated_inputs));

  Line 423:     return $hydrated_inputs[self::EXPLICIT_INPUT_NAME];

  Line 520:     $hydrated[self::EXPLICIT_INPUT_NAME] = $explicit_input['resolved'];

  Line 527:     foreach ($hydrated[self::EXPLICIT_INPUT_NAME] as $prop => $resolved_value) {

  Line 536:         unset($hydrated[self::EXPLICIT_INPUT_NAME][$prop]);

  Line 544:         unset($hydrated[self::EXPLICIT_INPUT_NAME][$prop]);

  Line 556:     $hydrated[self::EXPLICIT_INPUT_NAME] += $active_required_explicit_inputs;

  Line 1266:         [self::EXPLICIT_INPUT_NAME => $default_props_for_default_markup],


**Tool: grep**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Entity",
  "pattern": "function getComponentSource|getComponentSource\\(",
  "include": "*.php",
  "limit": 30
}
```

Found 10 matches
/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Entity/JavaScriptComponent.php:
  Line 334:       $existing_required_inputs = $existing_component->getComponentSource()


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Entity/ComponentInterface.php:
  Line 25:   public function getComponentSource(): ComponentSourceInterface;


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Entity/Component.php:
  Line 162:   public function getComponentSource(): ComponentSourceInterface {

  Line 180:   private function getComponentSourcePluginId(): string {

  Line 215:       static fn (Component $component): ?string => $component->getComponentSource()->getReferencedPluginClass(),

  Line 309:     $source = $this->getComponentSource();

  Line 386:         'source' => (string) $this->getComponentSource()->getPluginDefinition()['label'],

  Line 414:     if ($this->getComponentSource()->getPluginDefinition()['supportsImplicitInputs']) {

  Line 601:     $source = $this->getComponentSource();

  Line 662:       $category = $this->getComponentSource()->determineDefaultFolder();


**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/modules/canvas_ssr/tests/src/Kernel/RendererTest.php",
  "offset": 875,
  "limit": 45
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/modules/canvas_ssr/tests/src/Kernel/RendererTest.php, lines 875-919
875:       'throw new Error("SSR load crash"); export default function Root(){ return null; }',
876:     );
877:   }
878: 
879:   /**
880:    * Renders a component as a page does, through Canvas's component source.
881:    *
882:    * @param \Drupal\canvas\Entity\JavaScriptComponent $js_component
883:    *   The component.
884:    * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
885:    *   Set to the island's bubbled cacheability.
886:    *
887:    * @param-out \Drupal\Core\Cache\CacheableMetadata $cacheability
888:    *
889:    * @return string
890:    *   The HTML.
891:    */
892:   private function renderThroughComponentSource(JavaScriptComponent $js_component, ?CacheableMetadata &$cacheability = NULL): string {
893:     $component = Component::load(JsComponent::componentIdFromJavascriptComponentId((string) $js_component->id()));
894:     \assert($component instanceof Component);
895:     $build = $component->getComponentSource()->renderComponent([], [], $this->container->get('uuid')->generate(), FALSE);
896:     $renderer = $this->container->get('renderer');
897:     \assert($renderer instanceof RendererInterface);
898:     $output = (string) $renderer->renderInIsolation($build);
899:     $cacheability = CacheableMetadata::createFromRenderArray($build);
900: 
901:     return $output;
902:   }
903: 
904:   /**
905:    * Normalizes dynamic island values so exact HTML can be asserted.
906:    */
907:   private function normalizeIslandHtml(string $html): string {
908:     $normalized = trim($html);
909:     $normalized = preg_replace('/\s+/', ' ', $normalized) ?? '';
910:     $normalized = preg_replace('/ uid="[^"]*"/', ' uid="{uuid}"', $normalized) ?? '';
911:     $normalized = preg_replace('/ prefix="[^"]*"/', ' prefix="{prefix}"', $normalized) ?? '';
912:     $normalized = preg_replace('/ component-url="[^"]*"/', ' component-url="{component-url}"', $normalized) ?? '';
913:     $normalized = preg_replace('/ renderer-url="[^"]*"/', ' renderer-url="{renderer-url}"', $normalized) ?? '';
914:     $normalized = preg_replace('/ opts="[^"]*"/', ' opts="{opts}"', $normalized) ?? '';
915:     $canvas_path = $this->container->get(ExtensionPathResolver::class)->getPath('module', 'canvas');
916:     $normalized = preg_replace('#<script type="module" src="/' . preg_quote($canvas_path, '#') . '/packages/astro-hydration/dist/(?:canvas-)?client\.js\?[^"]+" blocking="render"></script>#', '<script type="module" src="{client-src}" blocking="render"></script>', $normalized) ?? '';
917:     $normalized = preg_replace('#<script type="module" src="/canvas/api/v0/auto-saves/js/js_component/[^"]+" blocking="render"></script>#', '<script type="module" src="{entry-src}" blocking="render"></script>', $normalized) ?? '';
918:     return $normalized;
919:   }
[Output truncated. Continue reading with offset: 920]

---

## Assistant

_Thinking:_

I have enough, but need be precise recommendation. There may be a `canvas_component` render element wrapper `RenderSafeComponentContainer` plugin type to render by component entity? Search `canvas_component` or `component` render elements. Glob failed because path pattern weird? I know AstroIsland. `RenderSafeComponentContainer` type `canvas_component` perhaps. Read file.

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Element/RenderSafeComponentContainer.php",
  "offset": 1,
  "limit": 130
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Element/RenderSafeComponentContainer.php, lines 1-130
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Drupal\canvas\Element;
6: 
7: use Drupal\Component\Utility\Xss;
8: use Drupal\Core\Cache\CacheableMetadata;
9: use Drupal\Core\Form\EnforcedResponseException;
10: use Drupal\Core\Form\FormAjaxException;
11: use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
12: use Drupal\Core\Render\Attribute\RenderElement;
13: use Drupal\Core\Render\Element\RenderElementBase;
14: use Drupal\Core\Render\Markup;
15: use Drupal\Core\Render\RenderContext;
16: use Drupal\Core\Render\RendererInterface;
17: use Drupal\Core\StringTranslation\TranslatableMarkup;
18: use Symfony\Component\DependencyInjection\ContainerInterface;
19: 
20: /**
21:  * Defines a render element that provides safety against an exception.
22:  */
23: #[RenderElement(self::PLUGIN_ID)]
24: final class RenderSafeComponentContainer extends RenderElementBase implements ContainerFactoryPluginInterface {
25: 
26:   public const PLUGIN_ID = 'component_container';
27: 
28:   /**
29:    * Constructs a new RenderSafeComponentContainer.
30:    */
31:   public function __construct(array $configuration, $plugin_id, $plugin_definition, protected RendererInterface $renderer) {
32:     parent::__construct($configuration, $plugin_id, $plugin_definition);
33:   }
34: 
35:   /**
36:    * {@inheritdoc}
37:    */
38:   public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
39:     return new static(
40:       $configuration,
41:       $plugin_id,
42:       $plugin_definition,
43:       $container->get('renderer'),
44:     );
45:   }
46: 
47:   /**
48:    * {@inheritdoc}
49:    */
50:   public function getInfo(): array {
51:     return [
52:       '#pre_render' => [
53:         [$this, 'renderComponent'],
54:       ],
55:       '#component_context' => '',
56:       '#component' => [],
57:       '#is_preview' => FALSE,
58:       '#component_uuid' => '',
59:     ];
60:   }
61: 
62:   public function renderComponent(array $element): array {
63:     $context = new RenderContext();
64:     $element['#children'] = $this->renderer->executeInRenderContext($context, function () use (&$element, $context) {
65:       try {
66:         return $this->renderer->render($element['#component']);
67:       }
68:       // @todo Remove when https://www.drupal.org/i/2367555 is fixed.
69:       catch (EnforcedResponseException | FormAjaxException $e) {
70:         throw $e;
71:       }
72:       catch (\Throwable $e) {
73:         // In this scenario because rendering fails the context isn't updated or
74:         // bubbled.
75:         // TRICKY: depending on where an exception is thrown, it is possible
76:         // that the render context is in a broken state. Typically, the context
77:         // count at this point should be 1. But in some cases (e.g. when a Twig
78:         // RuntimeError occurs), it may be >1. This would in turn trigger a
79:         // "Bubbling failed" assertion error in ::executeInRenderContext(). This
80:         // defeats the purpose of the RenderSafeComponentContainer! So, unwind
81:         // the render context to the top level when an exception occurs, so that
82:         // ::handleComponentException() can safely render a fallback.
83:         while ($context->count() > 1) {
84:           $context->update($element);
85:           $context->bubble();
86:         }
87:         $fallback = self::handleComponentException(
88:           $e,
89:           $element['#component_context'] ?? '',
90:           $element['#is_preview'] ?? FALSE,
91:           $element['#component_uuid'] ?? '',
92:           CacheableMetadata::createFromRenderArray($element['#component']),
93:         );
94:         // Convey to the caller that this component instance render crashed.
95:         $element['#render_crashed'] = TRUE;
96:         return $this->renderer->render($fallback);
97:       }
98:     });
99:     unset($element['#component']);
100:     unset($element['#pre_render']);
101:     if (!$context->isEmpty()) {
102:       $context->pop()->applyTo($element);
103:     }
104:     return $element;
105:   }
106: 
107:   public static function handleComponentException(\Throwable $e, string $componentContext, bool $isPreview, string $componentUuid, CacheableMetadata $component_exception_cacheability): array {
108:     $error_message = \sprintf('%s occurred during rendering of component %s in %s: %s', $e::class, $componentUuid, $componentContext, $e->getMessage());
109:     \Drupal::logger('canvas')->error($error_message);
110:     $is_verbose = \Drupal::configFactory()->get('system.logging')->get('error_level') === ERROR_REPORTING_DISPLAY_VERBOSE;
111:     if ($isPreview) {
112:       return [
113:         '#type' => 'container',
114:         '#attributes' => [
115:           'data-component-uuid' => $componentUuid,
116:         ],
117:         '#markup' => $is_verbose
118:           ? Markup::create('<pre style="white-space: pre-wrap"><code>' . Xss::filterAdmin($error_message) . '</code></pre>')
119:           : new TranslatableMarkup('Component failed to render, check logs for more detail.'),
120:       ];
121:     }
122:     $build = [
123:       '#type' => 'container',
124:       '#attributes' => [
125:         'data-component-uuid' => $componentUuid,
126:       ],
127:       '#markup' => $is_verbose
128:         ? Markup::create('<pre style="white-space: pre-wrap"><code>' . Xss::filterAdmin($error_message) . '</code></pre>')
129:         : new TranslatableMarkup('Oops, something went wrong! Site admins have been notified.'),
130:     ];
[Output truncated. Continue reading with offset: 131]

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Entity/Component.php",
  "offset": 145,
  "limit": 60
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Entity/Component.php, lines 145-204
145:   // @phpstan-ignore canvas.requireNeverReturnType
146:   public function __sleep(): array {
147:     // @see \Drupal\Core\Database\Connection::__sleep()
148:     // @see \Drupal\Core\Site\Settings::__sleep()
149:     throw new \LogicException('The Canvas Component config entity type should never be serialized; it should always be loaded when needed.');
150:   }
151: 
152:   /**
153:    * {@inheritdoc}
154:    */
155:   public function id(): string {
156:     return $this->id;
157:   }
158: 
159:   /**
160:    * {@inheritdoc}
161:    */
162:   public function getComponentSource(): ComponentSourceInterface {
163:     return $this->sourcePluginCollection()->get($this->getComponentSourcePluginId());
164:   }
165: 
166:   /**
167:    * Determines the Component Source plugin ID for the active version.
168:    *
169:    * The special `fallback` version automatically causes the `fallback`
170:    * Component Source plugin to be used.
171:    *
172:    * Note: if a reintroduced component no longer has the same schema/shape for
173:    * its explicit input, a meaningful error message will inform the user that
174:    * the stored explicit input is not valid explicit input.
175:    *
176:    * @see \Drupal\canvas\Entity\Component::onDependencyRemoval()
177:    * @see \Drupal\canvas\Plugin\Canvas\ComponentSource\Fallback
178:    * @see \Drupal\canvas\Element\RenderSafeComponentContainer
179:    */
180:   private function getComponentSourcePluginId(): string {
181:     return $this->active_version === ComponentInterface::FALLBACK_VERSION
182:       ? ComponentInterface::FALLBACK_VERSION
183:       : $this->source;
184:   }
185: 
186:   /**
187:    * {@inheritdoc}
188:    *
189:    * @throws \Drupal\Core\Config\Schema\SchemaIncompleteException
190:    *
191:    * @phpstan-ignore-next-line throws.unusedType
192:    */
193:   public function save() {
194:     return parent::save();
195:   }
196: 
197:   /**
198:    * Gets the unique (plugin) interfaces for passed Component config entity IDs.
199:    *
200:    * @param array<ComponentConfigEntityId> $ids
201:    *   A list of (unique) Component config entity IDs.
202:    *
203:    * @return string[]
204:    *   The corresponding list of PHP FQCNs. Depending on the component type,
[Output truncated. Continue reading with offset: 205]

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Entity/JavaScriptComponent.php",
  "offset": 1,
  "limit": 90
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Entity/JavaScriptComponent.php, lines 1-90
1: <?php
2: 
3: declare(strict_types=1);
4: 
5: namespace Drupal\canvas\Entity;
6: 
7: use Drupal\canvas\AutoSave\AutoSaveManager;
8: use Drupal\canvas\AutoSaveEntity;
9: use Drupal\canvas\CanvasUriDefinitions;
10: use Drupal\canvas\ClientSideRepresentation;
11: use Drupal\canvas\ComponentDoesNotMeetRequirementsException;
12: use Drupal\canvas\ComponentMetadataRequirementsChecker;
13: use Drupal\canvas\ComponentSource\ComponentSourceManager;
14: use Drupal\canvas\EntityHandlers\JavascriptComponentStorage;
15: use Drupal\canvas\EntityHandlers\VisibleWhenDisabledCanvasConfigEntityAccessControlHandler;
16: use Drupal\canvas\Exception\ConstraintViolationException;
17: use Drupal\canvas\JsonSchemaInterpreter\JsonSchemaObjectRef;
18: use Drupal\canvas\Plugin\Canvas\ComponentSource\JsComponent;
19: use Drupal\canvas\PropExpressions\StructuredData\Coalescer;
20: use Drupal\canvas\PropExpressions\StructuredData\EntityFieldBasedPropExpressionInterface;
21: use Drupal\canvas\PropExpressions\StructuredData\EvaluationResult;
22: use Drupal\canvas\PropExpressions\StructuredData\StructuredDataPropExpression;
23: use Drupal\canvas\PropExpressions\StructuredData\StructuredDataPropExpressionInterface;
24: use Drupal\canvas\PropShape\PropShape;
25: use Drupal\canvas\Resource\CanvasResourceLink;
26: use Drupal\canvas\Resource\CanvasResourceLinkCollection;
27: use Drupal\canvas\TypedData\BetterEntityDataDefinition;
28: use Drupal\Component\Assertion\Inspector;
29: use Drupal\Component\Gettext\PoItem;
30: use Drupal\Component\Plugin\Exception\PluginNotFoundException;
31: use Drupal\Core\Access\AccessResult;
32: use Drupal\Core\Cache\Cache;
33: use Drupal\Core\Cache\RefinableCacheableDependencyInterface;
34: use Drupal\Core\Config\Entity\ConfigEntityBase;
35: use Drupal\Core\Config\Entity\ConfigEntityTypeInterface;
36: use Drupal\Core\Entity\Attribute\ConfigEntityType;
37: use Drupal\Core\Entity\EntityStorageInterface;
38: use Drupal\Core\Entity\Query\QueryInterface;
39: use Drupal\Core\Entity\TypedData\EntityDataDefinitionInterface;
40: use Drupal\Core\File\FileUrlGeneratorInterface;
41: use Drupal\Core\StringTranslation\TranslatableMarkup;
42: use Drupal\Core\Theme\Component\ComponentMetadata;
43: use Drupal\Core\Url;
44: use Symfony\Component\Validator\ConstraintViolation;
45: 
46: /**
47:  * @phpstan-import-type JsonSchema from \Drupal\canvas\JsonSchemaInterpreter\JsonSchemaType
48:  */
49: #[ConfigEntityType(
50:   id: self::ENTITY_TYPE_ID,
51:   label: new TranslatableMarkup('Code component'),
52:   label_singular: new TranslatableMarkup('code component'),
53:   label_plural: new TranslatableMarkup('code components'),
54:   label_collection: new TranslatableMarkup('Code components'),
55:   admin_permission: self::ADMIN_PERMISSION,
56:   handlers: [
57:     'storage' => JavascriptComponentStorage::class,
58:     'access' => VisibleWhenDisabledCanvasConfigEntityAccessControlHandler::class,
59:   ],
60:   entity_keys: [
61:     'id' => 'machineName',
62:     'label' => 'name',
63:     'status' => 'status',
64:   ],
65:   config_export: [
66:     'machineName',
67:     'name',
68:     'type',
69:     'props',
70:     'required',
71:     'slots',
72:     'js',
73:     'css',
74:     'translatableStrings',
75:     'dataDependencies',
76:   ],
77:   constraints: [
78:     'JsComponentHasValidAndSupportedSdcMetadata' => NULL,
79:     'JsComponentAssetsMatchType' => NULL,
80:   ],
81: )]
82: final class JavaScriptComponent extends ConfigEntityBase implements CanvasAssetInterface, FolderItemInterface {
83: 
84:   use CanvasAssetLibraryTrait;
85:   use ConfigUpdaterAwareEntityTrait;
86: 
87:   public const string ENTITY_TYPE_ID = 'js_component';
88:   public const string ADMIN_PERMISSION = 'administer code components';
89:   private const string ASSETS_DIRECTORY = 'assets://astro-island/';
90: 
[Output truncated. Continue reading with offset: 91]

**Tool: read**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/modules/sdc_islands_preact/modules/sdc_islands_preact_demo/src/Controller/PreactDemoController.php",
  "offset": 45,
  "limit": 60
}
```

Read file /var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/custom/sdc_islands/modules/sdc_islands_preact/modules/sdc_islands_preact_demo/src/Controller/PreactDemoController.php, lines 45-85
45:       'page-title' => 'page-title.tsx',
46:       'teleport' => 'teleport.tsx',
47:       'panel' => 'panel.tsx',
48:     ], [
49:       'title' => 'useEffect sets document.title; Preact has no head API, so the server keeps the route title until the island hydrates',
50:       'teleport' => 'createPortal (react-dom → preact/compat) renders the toast into #sdc-teleport-target',
51:       'slots' => 'named slots arrive as props, the default slot as children; the empty "footer" slot shows the component’s fallback',
52:     ], [], fn (): array => [
53:       'button' => $this->demoPage->specimen('Button', 'Preact SDC · button.tsx', [
54:         '#type' => 'component',
55:         '#component' => 'sdc_islands_preact_demo:button',
56:         '#props' => ['label' => 'Add one'],
57:         '#attributes' => ['client:load' => TRUE],
58:       ]),
59:       'signals' => $this->demoPage->specimen('Shared signals', 'Preact SDC ×2 · signal-counter.tsx + store.ts', [
60:         'a' => [
61:           '#type' => 'component',
62:           '#component' => 'sdc_islands_preact_demo:signal-counter',
63:           '#props' => ['label' => 'Island A', 'step' => 1],
64:         ],
65:         'b' => [
66:           '#type' => 'component',
67:           '#component' => 'sdc_islands_preact_demo:signal-counter',
68:           '#props' => ['label' => 'Island B', 'step' => 5],
69:           '#slots' => ['default' => ['#markup' => '<p>Both islands import <code>total</code> from store.ts, so they count together.</p>']],
70:         ],
71:       ]),
72:       // Exactly what Canvas' JsComponent source builds for a code component:
73:       // a compiled default-export module rendered through #type astro_island.
74:       'code_component' => $this->demoPage->specimen('Code component', 'Canvas-style island · code-component.jsx', [
75:         '#type' => 'astro_island',
76:         '#name' => 'Demo code component',
77:         '#component_url' => $this->assetUrlResolver->url($fixture),
78:         '#props' => ['heading' => 'Rendered like a Canvas code component', 'items' => ['one', 'two', 'three']],
79:         '#import_maps' => $this->importMap->get(),
80:         '#cache' => ['tags' => $this->assetUrlResolver->getCacheableMetadata()->getCacheTags()],
81:       ]),
82:     ], 'sdc_islands_preact_demo/page');
83:   }
84: 
85: }

**Tool: grep**

**Input:**
```json
{
  "path": "/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src",
  "pattern": "RenderElement\\(",
  "include": "*.php",
  "limit": 50
}
```

Found 3 matches
/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Element/RenderSafeComponentContainer.php:
  Line 23: #[RenderElement(self::PLUGIN_ID)]


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Element/LinkedProp.php:
  Line 12: #[RenderElement('linked_prop')]


/var/home/woldtwerk/Repositories/woldtwerk/woldtwerk-websites/woldtwerk/web/modules/contrib/canvas/src/Element/AstroIsland.php:
  Line 75: #[RenderElement(self::PLUGIN_ID)]


---

## Assistant

_Thinking:_

I need decide whether to present internal ComponentSource method vs hand-built AstroIsland. User specifically "render code components from PHP render arrays?" User likely means existing code component config entity, not arbitrary JSX module. Best response yes with render array generated by component source:
```
use Drupal\canvas\Entity\Component;
use Drupal\canvas\Plugin\Canvas\ComponentSource\JsComponent;
```

$component = Component::load('js_component.sdc_ssr_teaser');
$build = $component->getComponentSource()->renderComponent(
 ['props' => ['title' => '...']],
 [], // slots?
 $uuid,
 FALSE,
);
$build['#slots'] = ...
```
But subagent says `ComponentSourceInterface` @internal, not public stable. Yet it's exact Canvas way and handles all. Could show as "Canvas's own path (currently internal API)" and alternative stable `astro_island` if own module. Should not overcomplicate. User likely wants practical. I can say no simple `#type => 'canvas_code_component'`; you call component source to get render array. Example exact:
```
$component = Component::load('js_component.sdc_ssr_teaser');
assert($component instanceof Component);

$build['teaser'] = $component->getComponentSource()->renderComponent(
  [
    'props' => [
      'title' => 'Hello from PHP',
      'tagline' => '...',
      'likes' => 3,
    ],
  ],
  [],
  $this->uuid->generate(),
  FALSE,
);
```
Do I need wrap `component_container`? For safe rendering and cache bubbling? Canvas uses `component_container` around. If returning directly in controller render array, render pipeline handles attachments/cache. `renderComponent()` includes `BubbleableMetadata::applyTo($build)` so good. Slots are separate setSlots call:
```
$source = $component->getComponentSource();
$build = $source->renderComponent(...);
$source->setSlots($build, [
 'default' => ['#plain_text' => '...'],
]);
```
But interface `setSlots` not on base? ComponentSourceWithSlotsInterface. `JsComponent` has setSlots. Could pass `slot_definitions` second arg not actual slot content. Should understand `$slot_definitions` expected to set #props canvas_slot_ids and perhaps compile imports; `setSlots` after. For code snippet without slots use empty. Add optional:
```
$source->setSlots($build, ['default' => ...])
```
Second arg slot_definitions must include names so canvas_slot_ids knows them. If just call `setSlots` after with default but slot_definitions empty, #props canvas_slot_ids empty; perhaps raw slots still render but Canvas client uses IDs? Should not show slots to avoid wrong. Could mention `#slots` can then be assigned for simple default slot. But exact user only asks render. Keep concise.

Alternative direct `astro_island`:
```
$build['my_component'] = [
 '#type' => 'astro_island',
 '#name' => 'My component',
 '#machine_name' => 'my_component',
 '#component_url' => $url,
 '#props' => ['title' => '...'],
 '#slots' => ['default' => ['#plain_text' => '...']],
 '#import_maps' => $globalImports->getImportMap(),
 '#cache' => ...
];
```
Should have `uuid` optional auto generated. If rendering configured code component, using direct AstroIsland manually means need build URL/imports/libraries; not recommended. Better use component source and note internal. If stability concern, custom wrapper service encapsulates internal call so update isolated. Could respond "Yes. The render element is `astro_island`, but for an existing Canvas code component, prefer letting Canvas build it" then code. Note API internal in Canvas 1.13, so wrap in own service if using in custom module. This is practical.

Should check exact Component config ID prefix. Existing demo config has `canvas.component.js_component.sdc_ssr_teaser` perhaps. Glob/read known.

Yes. **The actual render element is `astro_island`**. For an existing Canvas code component, the cleanest approach is to let Canvas build that render array so it also supplies the component URL, import map, libraries, translations, and cache metadata.

```php
use Drupal\canvas\Entity\Component;

$component = Component::load('js_component.sdc_ssr_teaser');

if ($component) {
  $source = $component->getComponentSource();

  $build['teaser'] = $source->renderComponent(
    [
      'props' => [
        'title' => 'Rendered from PHP',
        'tagline' => 'A Canvas code component in a normal render array',
        'likes' => 3,
      ],
    ],
    [], // Slot definitions.
    $this->uuid->generate(),
    FALSE, // Not a Canvas preview.
  );
}
```

Here `$this->uuid` is Drupal’s injected `uuid` service. The resulting array can be returned from a controller, placed in a block, or nested in another render array.

Slots are also possible:

```php
$source->setSlots($build['teaser'], [
  'default' => [
    '#plain_text' => 'Content supplied by PHP',
  ],
]);
```

The underlying element looks approximately like this:

```php
$build['teaser'] = [
  '#type' => 'astro_island',
  '#name' => 'My component',
  '#machine_name' => 'my_component',
  '#component_url' => $compiled_component_url,
  '#props' => ['title' => 'Hello'],
  '#slots' => [
    'default' => ['#plain_text' => 'Slot content'],
  ],
  '#import_maps' => $import_map,
];
```

I would **not** hand-build that lower-level array for a configured code component unless necessary—you would become responsible for its assets, import map, and cache dependencies.

One caveat: `ComponentSourceInterface::renderComponent()` is marked `@internal` in Canvas 1.13, even though Canvas itself uses this path. If we use it in custom code, I’d hide it behind one small project service/helper so a future Canvas API change only affects one place. Our `sdc_islands_preact` integration will then apply its SSR handling to the resulting island as usual.
