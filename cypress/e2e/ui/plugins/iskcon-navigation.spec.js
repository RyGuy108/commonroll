/// <reference types="cypress" />

const PLUGIN_ID = "iskcon-staff-ui";

const setPluginActive = (active) =>
    cy.makePrivateAdminAPICall("POST", `/plugins/api/plugins/${PLUGIN_ID}/${active ? "enable" : "disable"}`, null, [200, 400]);

const rememberAndSet = (active) => {
    let wasActive;
    before(() => {
        cy.makePrivateAdminAPICall("GET", "/plugins/api/plugins").then((response) => {
            wasActive = response.body.data.find((p) => p.id === PLUGIN_ID).isActive;
        });
        setPluginActive(active);
    });
    after(() => {
        setPluginActive(wasActive);
    });
};

describe("Sidebar sections and phone bottom bar with the ISKCON staff UI plugin", () => {
    rememberAndSet(true);

    it("groups the sidebar under section labels with one Today link", () => {
        cy.setupAdminSession();
        cy.visit("/people/list");
        cy.get("#sidebar-menu .nav-section-label").then(($labels) => {
            const names = [...$labels].map((el) => el.textContent.trim());
            expect(names).to.deep.equal(["Home", "Community", "Programs", "Operations", "Insights", "Administration"]);
        });
        cy.get('#sidebar-menu a[href$="/people/dashboard"]').should("have.length", 1).and("contain", "Today");
    });

    it("hides the bottom bar on wider screens", () => {
        cy.viewport(1440, 900);
        cy.setupAdminSession();
        cy.visit("/people/list");
        cy.get("#staffBottomNav").should("not.be.visible");
    });

    it("shows the bottom bar on phones and opens the Add sheet", () => {
        cy.viewport(390, 844);
        cy.setupAdminSession();
        cy.visit("/people/list");
        cy.get("#staffBottomNav").should("be.visible");
        cy.get("#bottomNavPeople").should("have.attr", "aria-current", "page");
        cy.get("#fab-container").should("not.be.visible");
        cy.get("#bottomNavAdd").click();
        cy.get("#staffAddSheet").should("be.visible").find('a[href$="/PersonEditor.php"]').should("be.visible");
        cy.get("#staffAddSheet .btn-close").click();
        cy.get("#staffAddSheet").should("not.be.visible");
        cy.get("#bottomNavMore").click();
        cy.get("#sidebar-menu").should("be.visible");
    });

    it("leaves Add out for a volunteer who cannot add records", () => {
        cy.viewport(390, 844);
        cy.setupPersonaSession("zero-permission-staff");
        cy.visit("/people/dashboard");
        cy.get("#staffBottomNav").should("be.visible");
        cy.get("#bottomNavAdd").should("not.exist");
    });
});

describe("Stock navigation without the plugin", () => {
    rememberAndSet(false);

    it("has no section labels or bottom bar", () => {
        cy.viewport(390, 844);
        cy.setupAdminSession();
        cy.visit("/people/list");
        cy.get("#staffBottomNav").should("not.exist");
        cy.get("#sidebar-menu .nav-section-label").should("not.exist");
    });
});
