/// <reference types="cypress" />

// Slice 3: the dashboard's "Today" view and D5 (ChurchCRM project links are
// hidden from volunteers, kept for admins).

const PLUGIN_ID = "iskcon-staff-ui";
const MAROON = "rgb(123, 30, 43)";
// cypress-axe's default path to axe-core resolves outside the repo in CI, so name it from the project root.
const AXE = { axeCorePath: "node_modules/axe-core/axe.min.js" };
const WCAG_AA = { runOnly: { type: "tag", values: ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"] } };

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

describe("ISKCON staff UI: dashboard Today view", () => {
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

    it("opens today's events when there are any", () => {
        const events = [{ id: 7, title: "Evening Aarti", typeName: "Worship", start: new Date().toISOString(), checkedIn: 0, totalAttendees: 0 }];
        cy.intercept("GET", "**/api/events/today*", { body: { events } }).as("today");
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.wait("@today");
        cy.get("#todayEventsBody").should("be.visible").and("contain", "Evening Aarti");
        cy.get("#todayEventsToggle").should("have.attr", "aria-expanded", "true");
        cy.get("#todayEventsToggle").click();
        cy.get("#todayEventsBody").should("not.be.visible");
    });

    it("keeps the events card closed when there are none", () => {
        cy.intercept("GET", "**/api/events/today*", { body: { events: [] } }).as("today");
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.wait("@today");
        cy.get("#todayEventsCount").should("contain", "No Events Today");
        cy.get("#todayEventsBody").should("not.be.visible");
    });

    it("shows the stat cards in one neutral style", () => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.get(".row-cards .card-sm .avatar").each(($avatar) => {
            expect(getComputedStyle($avatar[0]).color).to.eq(MAROON);
        });
    });

    it("hides ChurchCRM project links from volunteers", () => {
        cy.setupStandardSession();
        cy.visit("/people/dashboard");
        cy.get("#communityFeedbackCount").should("not.exist");
        cy.get("footer.footer a[href*='getChurchCRM']").should("not.exist");
        cy.get("#supportMenu").click();
        cy.get("#reportIssue").should("not.exist");
        cy.get('.dropdown-menu a[href*="discord.gg"]').should("not.exist");
        cy.get('.dropdown-menu a[href*="docs.churchcrm.io/contributing"]').should("not.exist");
    });

    it("keeps them for admins", () => {
        cy.setupAdminSession();
        cy.visit("/people/dashboard");
        cy.get("footer.footer a[href*='getChurchCRM']").should("exist");
        cy.get("#supportMenu").click();
        cy.get("#reportIssue").should("exist");
    });

    it("passes the WCAG 2.2 AA checks on the dashboard", () => {
        cy.intercept("GET", "**/api/events/today*", { body: { events: [] } });
        cy.setupStandardSession();
        [
            [390, 844],
            [768, 1024],
            [1440, 900],
        ].forEach(([width, height]) => {
            cy.viewport(width, height);
            cy.visit("/people/dashboard");
            cy.get("#peopleStatsDashboard").should("be.visible");
            cy.injectAxe(AXE);
            checkA11yNamed(".page-body");
        });
    });
});
