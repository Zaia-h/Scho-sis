function addDocument() {
    const container = document.getElementById("additionalDocs");

    const title = document.createElement("input");
    title.type = "text";
    title.name = "doc_title[]";
    title.placeholder = "Document Title";

    const desc = document.createElement("input");
    desc.type = "text";
    desc.name = "doc_desc[]";
    desc.placeholder = "Description";

    const file = document.createElement("input");
    file.type = "file";
    file.name = "doc_file[]";

    container.appendChild(title);
    container.appendChild(desc);
    container.appendChild(file);
}
