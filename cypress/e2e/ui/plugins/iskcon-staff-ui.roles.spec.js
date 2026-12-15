/// <reference types="cypress" />

// Release check: what an admin and a volunteer can each reach under the staff UI (D6: admin and volunteer accounts).
// Uses the synthetic test personas only.

const PLUGIN_ID = "iskcon-staff-ui";

const setPluginActive = (active) =>
    cy.makePrivateAdminAPICall("POST", `/plugins/api/plugins/${PLUGIN_ID}/${active ? "enable" : "disable"}`, null, [200, 400]);

const expectPage = (path) =>
    cy.request({ url: path, failOnStatusCode: false, followRedirect: false }).its("status").should("eq", 200);

// A signed-in non-admin at the admin dashboard address goes to their own home page instead.
const expectSentHome = (path) =>
    cy.request({ url: path, failOnStatusCode: false, followRedirect: false }).then((response) => {
        expect(response.status, path).to.eq(302);
        expect(response.headers.location, path).not.to.include("/admin");
    });

const expectDenied = (path, role) =>
    cy.request({ url: path, failOnStatusCode: false, followRedirect: false }).then((response) => {
        expect(response.status, path).to.eq(302);
        expect(response.headers.location, path).to.include(`v2/access-denied?role=${role}`);
    });

describe("ISKCON staff UI: roles", () => {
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

    describe("admin", () => {
        beforeEach(() => {
            cy.setupPersonaSession("church-admin");
        });

        it("reaches the admin, finance and people dashboards", () => {
            ["/admin/", "/finance/", "/people/dashboard", "/admin/import/csv"].forEach(expectPage);
        });

        it("keeps the ChurchCRM project links", () => {
            cy.visit("/people/dashboard");
            cy.get("#reportIssue").should("exist");
            cy.get('a[href$="/v2/community-feedback"]').should("exist");
        });
    });

    describe("volunteer", () => {
        beforeEach(() => {
            // Add, Edit and Manage My Ministries; no admin or finance rights.
            cy.setupPersonaSession("office-staff");
        });

        it("reaches the people and events pages", () => {
            ["/people/dashboard", "/event/dashboard"].forEach(expectPage);
        });

        it("is turned away from admin and finance pages", () => {
            expectSentHome("/admin/");
            ["/admin/import/csv", "/admin/system/users"].forEach((path) => expectDenied(path, "Admin"));
            expectDenied("/finance/", "Finance");
        });

        it("sees no ChurchCRM project links", () => {
            cy.visit("/people/dashboard");
            cy.get("#reportIssue").should("not.exist");
            cy.get('a[href$="/v2/community-feedback"]').should("not.exist");
            cy.get("#systemUpdateMenuItem").should("have.class", "d-none");
        });
    });

    describe("finance coordinator", () => {
        beforeEach(() => {
            cy.setupPersonaSession("finance-only");
        });

        it("reaches finance but not admin", () => {
            expectPage("/finance/");
            expectSentHome("/admin/");
            expectDenied("/admin/system/users", "Admin");
        });
    });
});
