@local @local_oercourses
# Author: Fliega (http://fliega.com)
Feature: Build a course from OER modules and keep it up to date
  In order to offer courses built from open educational resources
  As a teacher
  I need to collect modules in a cart, request a course and handle upstream changes

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email              |
      | lena     | Lena      | Müller   | lena@example.com   |
    And the following "categories" exist:
      | name       | category | idnumber |
      | Informatik | 0        | INF      |
    And the following "role assigns" exist:
      | user | role          | contextlevel | reference |
      | lena | coursecreator | Category     | INF       |
    And the following "local_oercourses > sources" exist:
      | name            | repourl                                 | branch | licensespdx |
      | Statistik offen | https://github.com/example-uni/statistik | main   | CC-BY-4.0   |
    And the following "local_oercourses > modules" exist:
      | source          | filepath                | moduletitle             |
      | Statistik offen | kapitel/01_mittelwert.md | Mittelwert und Median  |
      | Statistik offen | kapitel/02_varianz.md    | Varianz                |

  Scenario: Search modules, fill the cart and request the course
    Given I log in as "lena"
    And I visit "/local/oercourses/builder.php"
    When I set the field "Search" to "Varianz"
    And I press "Search"
    Then I should see "Varianz"
    And I should not see "Mittelwert und Median"
    And I press "Add to course"
    And I should see "CC-BY-4.0"
    And I set the following fields to these values:
      | Course full name  | Grundlagen der Statistik |
      | Course short name | GS-WS26                  |
    And I press "Build course"
    And I should see "The course will be built in the background."
    And I should see "Grundlagen der Statistik"

  Scenario: Course creators find the builder from the course listing and search in English or German
    Given I log in as "lena"
    And I am on course index
    When I follow "Build from OER"
    Then I should see "sources searchable, 2 modules"
    And I should see "Approved sources that are not indexed yet"
    And I set the field "Search" to "statistics"
    And I press "Search"
    And I should see "Mittelwert und Median"
    And I should see "Varianz"
    And I set the field "Search" to "Varianz regression"
    And I press "Search"
    And I should see "No module matches all of your words"
    And I should see "Varianz"

  Scenario: Teachers see upstream changes and keep or update their modules
    Given the following "courses" exist:
      | fullname                 | shortname | category |
      | Grundlagen der Statistik | GS1       | INF      |
    And the following "course enrolments" exist:
      | user | course | role           |
      | lena | GS1    | editingteacher |
    And the following "activities" exist:
      | activity | name    | course | idnumber |
      | book     | Varianz | GS1    | book1    |
    And the following "local_oercourses > syncs" exist:
      | course | activity | source          | filepath              | status   | latestsha                                |
      | GS1    | book1    | Statistik offen | kapitel/02_varianz.md | outdated | bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb |
    And I log in as "lena"
    When I am on the "GS1" "local_oercourses > Updates" page
    Then I should see "Generated modules with upstream changes: 1."
    And I should see "Update available" in the "Varianz" "table_row"
    And I press "Keep as is"
    And I should see "The module was kept as it is."
    And I should see "Up to date" in the "Varianz" "table_row"

  @javascript
  Scenario: Python code of a Book runs without access to the page
    Given the OER Python runner uses the test interpreter
    And the following "courses" exist:
      | fullname                 | shortname | category |
      | Grundlagen der Statistik | GS1       | INF      |
    And the following "course enrolments" exist:
      | user | course | role           |
      | lena | GS1    | editingteacher |
    And the following "activities" exist:
      | activity | name    | course | idnumber |
      | book     | Varianz | GS1    | book1    |
    And the following "mod_book > chapters" exist:
      | book    | title | contentformat | content |
      | Varianz | Code  | 1 | <div class="local-oercourses-cell local-oercourses-lang-python"><pre class="local-oercourses-code"><code>import js</code></pre></div> |
    And the following "local_oercourses > syncs" exist:
      | course | activity | source          | filepath              |
      | GS1    | book1    | Statistik offen | kapitel/02_varianz.md |
    When I am on the "book1" "book activity" page logged in as "lena"
    And I press "Run"
    Then I should see "page blocked, cookies blocked"

  @javascript
  Scenario: A student stops Python code that never ends and runs other code afterwards
    Given the OER Python runner uses the test interpreter
    And the following "courses" exist:
      | fullname                 | shortname | category |
      | Grundlagen der Statistik | GS1       | INF      |
    And the following "users" exist:
      | username | firstname | lastname |
      | max      | Max       | Keller   |
    And the following "course enrolments" exist:
      | user | course | role    |
      | max  | GS1    | student |
    And the following "activities" exist:
      | activity | name    | course | idnumber |
      | book     | Varianz | GS1    | book1    |
    And the following "mod_book > chapters" exist:
      | book    | title | contentformat | content |
      | Varianz | Code  | 1 | <div class="local-oercourses-cell local-oercourses-lang-python"><pre class="local-oercourses-code"><code>while True: pass</code></pre></div> |
    And the following "local_oercourses > syncs" exist:
      | course | activity | source          | filepath              |
      | GS1    | book1    | Statistik offen | kapitel/02_varianz.md |
    When I am on the "book1" "book activity" page logged in as "max"
    And I should not see "Stop" in the ".local-oercourses-toolbar" "css_element"
    And I run the Python code and stop it after two seconds
    Then I should see "Stopped."
    And I press "Edit"
    And I set the field with xpath "//textarea[@aria-label='Python code']" to "import js"
    And I press "Run"
    And I should see "page blocked, cookies blocked"

  Scenario: Teachers add a repository only when the site allows it
    Given the following "permission overrides" exist:
      | capability                      | permission | role          | contextlevel | reference |
      | local/oercourses:usecustomrepos | Allow      | coursecreator | Category     | INF       |
    And I log in as "lena"
    When I visit "/local/oercourses/builder.php"
    Then I should not see "Add a repository"
    And the following config values are set as admin:
      | allowcustomrepos | 1 | local_oercourses |
    And I visit "/local/oercourses/builder.php"
    And I follow "Add a repository"
    And I should see "Legal notice"
    And I set the field "Repository" to "https://gitlab.com/x/y"
    And I press "Add a repository"
    And I should see "Enter a GitHub repository URL"

  @javascript @accessibility
  Scenario: The course builder meets accessibility standards
    Given I log in as "lena"
    When I visit "/local/oercourses/builder.php"
    Then the page should meet accessibility standards
