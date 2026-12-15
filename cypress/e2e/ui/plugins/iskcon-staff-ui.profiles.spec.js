/// <reference types="cypress" />

// Slice 4: person and household profiles and their editors.

const PLUGIN_ID = "iskcon-staff-ui";
const MAROON = "rgb(123, 30, 43)";
// cypress-axe's default path to axe-core resolves outside the repo in CI, so name it from the project root.
const AXE = { axeCorePath: "node_modules/axe-core/axe.min.js" };
const WCAG_AA = { runOnly: { type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] } };
const VIEWPORTS = [
    [390, 844],
    [768, 1024],
    [1440, 900],
];

// Collect each violation's rule and elements so a failure names them in the CI report.
const checkA11yNamed = (context) => {
    const found = [];
    cy.checkA11y(
        context,
        WCAG_AA,
        (violations) => {
            violations.forEach((v) => {
                found.push(`${v.id} (${v.impact}): ${v.nodes.map((n) => n.target.join(" ")).join(", ")}`);
            });
        },
        true,
    );
    cy.then(() => {
        if (found.length > 0) {
            throw new Error(`axe WCAG 2.2 AA violations: ${found.join(" | ")}`);
        }
    });
};

const setPluginActive = (active) =>
    cy.makePrivateAdminAPICall("POST", `/plugins/api/plugins/${PLUGIN_ID}/${active ? "enable" : "disable"}`, null, [200, 400]);

const checkPage = (path, ready) => {
    VIEWPORTS.forEach(([width, height]) => {
        cy.viewport(width, height);
        cy.visit(path);
        cy.get(ready).first().should("be.visible");
        cy.injectAxe(AXE);
        checkA11yNamed(".page-body");
    });
};

describe("ISKCON staff UI: profiles and editors", () => {
    let wasActive;

    before(() => {
        cy.makePrivateAdminAPICall("GET", "/plugins/api/plugins").then((response) => {
            wasActive = response.body.data.find((p) => p.id === PLUGIN_ID).isActive;
        });
        setPluginActive(true);
    });

    after(() => {
        setPluginActive(wasActive);
    });

    beforeEach(() => {
        cy.setupAdminSession();
    });

    it("names the household arrows and row menus", () => {
        cy.visit("/people/family/1");
        cy.get("#lastFamily .visually-hidden").should("not.be.empty");
        cy.get("#nextFamily .visually-hidden").should("not.be.empty");
        cy.get(".member-table [data-bs-toggle='dropdown']").each(($button) => {
            expect($button.attr("aria-label")).to.match(/\S+: \S+/);
        });
    });

    it("marks the open tab in maroon", () => {
        cy.visit("/people/family/1");
        cy.get(".nav-pills .nav-link.active")
            .first()
            .should(($tab) => {
                expect(getComputedStyle($tab[0]).backgroundColor).to.eq(MAROON);
            });
    });

    it("labels every household member field in the editor", () => {
        cy.visit("/FamilyEditor.php?FamilyID=1");
        cy.get("input[name^='FirstName'], select[name^='Gender'], select[name^='BirthMonth']").each(($field) => {
            expect($field.attr("aria-label"), $field.attr("name")).to.match(/\d+$/);
        });
    });

    it("labels the date of death in the person editor", () => {
        cy.visit("/PersonEditor.php?PersonID=2");
        cy.get("#DateDeceased").should("have.attr", "aria-labelledby", "DeceasedLabel");
        cy.get("#DeceasedLabel").should("exist");
    });

    it("passes the WCAG 2.2 AA checks on the person profile", () => {
        checkPage("/people/view/2", ".page-body .card");
    });

    it("passes the WCAG 2.2 AA checks on the household profile", () => {
        checkPage("/people/family/1", ".member-table");
    });

    it("passes the WCAG 2.2 AA checks in the person editor", () => {
        checkPage("/PersonEditor.php?PersonID=2", "#DeceasedLabel");
    });

    it("passes the WCAG 2.2 AA checks in the household editor", () => {
        checkPage("/FamilyEditor.php?FamilyID=1", "input[name^='FirstName']");
    });
});
