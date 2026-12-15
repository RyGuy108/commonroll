/// <reference types="cypress" />

const accessibleName = (el) => {
    const labelledBy = (el.getAttribute("aria-labelledby") || "")
        .split(/\s+/)
        .map((id) => (id ? el.ownerDocument.getElementById(id)?.textContent : ""))
        .join(" ");
    const labels = el.labels ? [...el.labels].map((label) => label.textContent).join(" ") : "";
    return [el.getAttribute("aria-label"), labelledBy, labels, el.textContent, el.getAttribute("alt")]
        .map((part) => (part || "").trim())
        .find((part) => part !== "");
};

describe("Staff page shell", () => {
    beforeEach(() => {
        cy.setupStandardSession();
        cy.visit("/people/list");
    });

    it("declares the page language", () => {
        cy.document().its("documentElement.lang").should("match", /^[a-z]{2,3}(-[A-Za-z0-9]+)*$/);
    });

    it("has one main landmark holding the only h1, and the skip link targets it", () => {
        cy.get("main").should("have.length", 1).and("have.id", "main-content");
        cy.get("h1").should("have.length", 1).and("have.class", "page-title").and("contain", "Person Listing");
        cy.get("main h1.page-title").should("exist");
        cy.get("a.skip-link").should("have.attr", "href", "#main-content");
    });

    it("names the sidebar and breadcrumb navigation", () => {
        cy.get("nav#sidebar-menu").should("have.attr", "aria-label").and("not.be.empty");
        cy.get("nav ol.breadcrumb").parent("nav").should("have.attr", "aria-label").and("not.be.empty");
        cy.get("aside").should("not.exist");
    });

    it("gives every top bar control and the search box a name", () => {
        cy.get("#topbar a, #topbar button, #topbar input").each(($el) => {
            expect(accessibleName($el[0]), $el[0].outerHTML.slice(0, 120)).to.be.a("string").and.not.be.empty;
        });
        cy.get("label[for=globalSearch]").should("exist");
    });

    it("labels a non-administrator as staff", () => {
        cy.get('[aria-label="Open user menu"] .text-secondary').should("have.text", "Staff");
    });
});
