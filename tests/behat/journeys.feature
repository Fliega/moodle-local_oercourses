@local @local_oercourses
# Author: Fliega (http://fliega.com)
Feature: Work with open material over a longer time and in several roles
  In order to rely on the course builder in daily work
  As a teacher, a manager or a student
  I need to find my input again and to reach only what is meant for me

  Background:
    Given the following "users" exist:
      | username | firstname | lastname  |
      | lena     | Lena      | Müller    |
      | ada      | Ada       | O'Brien   |
      | max      | Max       | Keller    |
    And the following "categories" exist:
      | name              | category | idnumber |
      | Statistics & data | 0        | STAT     |
      | Zoology           | 0        | ZOO      |
    And the following "courses" exist:
      | fullname                | shortname | category |
      | Tests A & B, part 1     | TAB1      | STAT     |
    And the following "course enrolments" exist:
      | user | course | role           |
      | lena | TAB1   | editingteacher |
      | max  | TAB1   | student        |
    And the following "role assigns" exist:
      | user | role          | contextlevel | reference |
      | lena | coursecreator | Category     | STAT      |
      | lena | coursecreator | Category     | ZOO       |
      | ada  | manager       | System       |           |
    And the following "local_oercourses > sources" exist:
      | name            | repourl                                  | branch | licensespdx |
      | Statistik offen | https://github.com/example-uni/statistik | main   | CC-BY-4.0   |
    And the following "local_oercourses > modules" exist:
      | source          | filepath          | moduletitle              |
      | Statistik offen | kapitel/01_t.md   | The t-test for A & B     |
      | Statistik offen | kapitel/02_var.md | Variance                 |

  Scenario: A teacher plans a course with comparisons in all names and finds everything again after each step
    Given I log in as "lena"
    And I visit "/local/oercourses/builder.php"
    When I set the following fields to these values:
      | Course full name  | Is n<30 enough? A & B |
      | Course short name | N<30                  |
      | Category          | Zoology               |
    And I click on "Add to course: The t-test for A & B" "button"
    Then the field "Course full name" matches value "Is n< 30 enough? A & B"
    And the field "Course short name" matches value "N< 30"
    And the field "Category" matches value "Zoology"
    And I set the field "Title of section 1" to "Reject if p<0.05"
    And I click on "Add to course: Variance" "button"
    And the field "Title of section 1" matches value "Reject if p< 0.05"
    And the field "Category" matches value "Zoology"
    And I press "Build course"
    And I should see "The course will be built in the background."
    And I should see "Is n< 30 enough? A & B"
    And I should see "Modules: 2, sections: 1"
    # The next course starts empty.
    And I visit "/local/oercourses/builder.php"
    And the field "Course full name" matches value ""

  Scenario: A search with a comparison is kept while modules are added
    Given I log in as "lena"
    And I visit "/local/oercourses/builder.php"
    When I set the field "Search" to "variance p<0.05"
    And I press "Search"
    Then the field "Search" matches value "variance p<0.05"
    And I click on "Add to course: Variance" "button"
    And the field "Search" matches value "variance p<0.05"

  @javascript
  Scenario: Enter in the name of the course saves the plan and removes nothing
    Given I log in as "lena"
    And I visit "/local/oercourses/builder.php"
    And I click on "Add to course: Variance" "button"
    And I press "Add section"
    When I set the field "Course full name" to "Statistics for biologists"
    And I press the enter key
    Then the field "Course full name" matches value "Statistics for biologists"
    And I should see "Variance" in the "#local-oercourses-cartform" "css_element"
    And "input[name='sectiontitle[1]']" "css_element" should exist

  @javascript
  Scenario: The same module is added in two tabs
    Given I log in as "lena"
    And I visit "/local/oercourses/builder.php"
    When I open the same OER page in a second tab
    And I click on "Add to course: Variance" "button"
    And I should see "Module added to the course."
    And I switch to the main window
    And I click on "Add to course: Variance" "button"
    Then I should see "Module added to the course."
    And "//*[@id='local-oercourses-cartform']//li[contains(., 'Variance')][2]" "xpath_element" should not exist

  Scenario: After a long break a manager is back at the source, and nothing has changed
    Given I log in as "ada"
    And I navigate to "Plugins > Local plugins > OER course generator > OER source registry" in site administration
    And I press "Edit" action in the "Statistik offen" report row
    And I set the field "Name" to "Too late"
    When the session of "ada" ends for the OER course builder
    And I press "Save changes"
    And I set the field "Username" to "ada"
    And I set the field "Password" to "ada"
    And I press "Log in"
    Then the field "Name" matches value "Statistik offen"
    And the field "Repository" matches value "https://github.com/example-uni/statistik"
    And I set the field "Name" to "Is n<30 enough?"
    And I press "Save changes"
    And I should see "Is n< 30 enough?" in the "example-uni/statistik" "table_row"

  Scenario: After a long break a teacher is back at the form for a repository
    Given the following config values are set as admin:
      | allowcustomrepos | 1 | local_oercourses |
    And the following "permission overrides" exist:
      | capability                      | permission | role          | contextlevel | reference |
      | local/oercourses:usecustomrepos | Allow      | coursecreator | Category     | ZOO       |
    And I log in as "lena"
    And I am on course index
    And I follow "Zoology"
    And I follow "Build from OER"
    And I follow "Add a repository"
    And I set the field "Repository" to "https://github.com/example-uni/kurs"
    When the session of "lena" ends for the OER course builder
    And I press "Add a repository"
    And I set the field "Username" to "lena"
    And I set the field "Password" to "lena"
    And I press "Log in"
    Then the field "Repository" matches value ""
    And I should see "Legal notice"
    And I press "Cancel"
    And the field "Category" matches value "Zoology"

  @javascript
  Scenario: Two teachers decide about the same change
    Given the following "activities" exist:
      | activity | name     | course | idnumber |
      | book     | Variance | TAB1   | book1    |
    And the following "local_oercourses > syncs" exist:
      | course | activity | source          | filepath          | status   | latestsha                                |
      | TAB1   | book1    | Statistik offen | kapitel/02_var.md | outdated | bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb |
    And I am on the "TAB1" "local_oercourses > Updates" page logged in as "lena"
    When I open the same OER page in a second tab
    And I press "Keep as is"
    And I should see "The module was kept as it is."
    And I switch to the main window
    And I press "Update"
    Then I should see "Up to date" in the "Variance" "table_row"
    And I should not see "Update available"

  @javascript
  Scenario Outline: Pages are closed for people without the right
    Given I log in as "<user>"
    Then the page "builder.php" of the OER course generator is refused
    And the page "sources.php" of the OER course generator is refused
    And the page "edit.php" of the OER course generator is refused
    And the page "history.php?id=1" of the OER course generator is refused
    And the page "import.php?categoryid=1" of the OER course generator is refused
    And the page "job.php" of the OER course generator is refused

    Examples:
      | user  |
      | max   |
      | guest |

  @javascript
  Scenario: A student cannot open the updates of the course, a course creator not the registry
    Given I am on the "TAB1" "course" page logged in as "max"
    Then I should not see "OER updates"
    And the page "updates.php?id=1" of the OER course generator is refused
    And I log out
    And I log in as "lena"
    And the page "sources.php" of the OER course generator is refused
    And the page "edit.php?repourl=https://github.com/a/b" of the OER course generator is refused
