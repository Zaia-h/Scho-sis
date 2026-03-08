// Initialize Icons

let currentRowEditing = null; 
let rowTable = null;
let row=null;
const allFields = ["amount", "slots", "deadline",  "status"]; 
let criteriaCount = 0;  


lucide.createIcons();
// Simple SPA Routing Logic
    function showPage(pageId) { 
        document.querySelectorAll('.content-area').forEach(page => {
page.classList.remove('active'); //Gets
});
        document.querySelectorAll('.nav-item').forEach(item => {
item.classList.remove('active');
}); 
        document.getElementById('page-' + pageId).classList.add('active');

        const normalizedId = pageId.replace(/-/g, ' ');
        const activeNav = Array.from(document.querySelectorAll('.nav-item')).find(item =>
        item.innerText.toLowerCase().includes(normalizedId)
);     
        if(activeNav) activeNav.classList.add('active');
// Update Breadcrumb or showing kung nasaang page ka na
            const breadcrumb = document.getElementById('header-breadcrumb');
            const pageTitle = pageId.charAt(0).toUpperCase() + pageId.slice(1);
            breadcrumb.innerHTML = `<i data-lucide="layout-dashboard" style="width:14px"></i>
            Admin Dashboard / ${pageTitle}`;
            window.location.hash = pageId;
            if (pageId === 'reports') {
                populateScholarshipFilterFromApi("reportScholarshipFilter", "All Scholarships");
                filterReportTable();
            }
            lucide.createIcons();
            //gets
}



//for pop up div
    function openModal() {
        document.getElementById('addModal').style.display = 'flex';
            //i think i need to create id for each input so thats getelementbyid
            //then eavery input should stored in the table, byt idk how to d that
    }
    function closeModal() {
        document.getElementById('addModal').style.display = 'none';
}

  /*  function createModal(){
       const newName= document.getElementById('add-name').value;
       const newDesc= document.getElementById('add-desc').value;
       const newAmount= document.getElementById('add-amount').value;
       const newSlots= document.getElementById('add-slots').value;
       const newDeadline= document.getElementById('add-deadline').value;
       const newStat= document.getElementById('add-status').value;
       const newReqs= document.getElementById('add-reqs').value;
       const tbody = document.getElementById('tableBody');
       const row = document.createElement('tr');
    
       row.innerHTML=`
       <td>
       <strong>${newName}</strong><br>
       <small>${newDesc}</small>
       </td> 
       <td>${newAmount}</td>
       <td>${newSlots}</td>
       <td>${newDeadline}</td>
       <td><span class="badge badge-active">${newStat}</span></td>
       <td>
       <button class="edit-btn" onclick="openEditModal(this)">E</button>
       <button class="delete-btn" onclick="deleteScholarship(this)">T</button>
       </td>
      `;
        row.dataset.newReqs=newReqs;
        row.dataset.newDesc=newDesc;



      tbody.appendChild(row);
    closeModal();
    }

*/
    function openEditModal(button){
            //pre fills the inputs
      /*  const row = button.closest('tr');
        currentRowEditing=row;
       
        const cells = row.querySelectorAll("td");
        console.log(cells);

        const strong = cells[0].querySelector("strong");
        const small = cells[0].querySelector("small");

        //currentRowEditing = row;
        //const tds = Array.from(row.children);
         document.getElementById("edit-name").value=strong.textContent.trim();
         document.getElementById("edit-desc").value=small.textContent.trim();
        console.log(allFields);
        
        allFields.forEach((field, index) => {
            const input = document.getElementById('edit-'+ field);
            console.log(input);
            console.log(field);

            if (input){
                let value =cells[index+1].textContent.trim();
                console.log(value);
                if (field==="amount"){
                    value=value.replace(/[₱,]/g,"");
                }
                input.value=value;
            }
        });*/
        //console.log(input);
        document.getElementById('editModal').style.display = 'flex';
    }
       
    function closeEditModal() {
document.getElementById('editModal').style.display = 'none';

}

// ========== UNIVERSAL TABLE FILTER ENGINE ==========

/**
 * Generic filter function for any table.
 * @param {string} tableId - The table element ID
 * @param {string} counterId - The counter element ID to update
 * @param {Array} filters - Array of {attr, value} objects to match against data-* attributes
 * @param {string} searchText - Text to search across all data attributes
 */
function universalFilter(tableId, counterId, filters, searchText) {
    const table = document.getElementById(tableId);
    if (!table) return;

    const rows = table.querySelectorAll("tbody tr[data-name]");
    let visibleCount = 0;

    rows.forEach(row => {
        // Search across name + student number
        const name = (row.dataset.name || "").toLowerCase();
        const studentnum = (row.dataset.studentnum || "").toLowerCase();
        const searchMatch = !searchText || name.includes(searchText) || studentnum.includes(searchText);

        // Apply all dropdown filters
        let filtersMatch = true;
        for (const f of filters) {
            if (f.value) {
                const rowVal = (row.dataset[f.attr] || "").toLowerCase();
                if (rowVal !== f.value.toLowerCase()) {
                    filtersMatch = false;
                    break;
                }
            }
        }

        const isVisible = searchMatch && filtersMatch;
        row.style.display = isVisible ? "" : "none";
        if (isVisible) visibleCount++;
    });

    const counter = document.getElementById(counterId);
    if (counter) counter.textContent = visibleCount;
}

/**
 * Populate a <select> dropdown with unique values from a table column data attribute.
 * @param {string} tableId - Table element ID
 * @param {string} selectId - Select element ID to populate
 * @param {string} dataAttr - The data-* attribute name (without 'data-' prefix)
 * @param {string} defaultLabel - The "All ..." first option label
 */
function populateFilterDropdown(tableId, selectId, dataAttr, defaultLabel) {
    const table = document.getElementById(tableId);
    const select = document.getElementById(selectId);
    if (!table || !select) return;

    const rows = table.querySelectorAll("tbody tr[data-name]");
    const values = new Set();

    rows.forEach(row => {
        const val = (row.dataset[dataAttr] || "").trim();
        if (val && val !== '-') values.add(val);
    });

    // Clear existing options (keep the first "All" option)
    select.innerHTML = `<option value="">${defaultLabel}</option>`;

    // Sort and add
    Array.from(values).sort().forEach(val => {
        const opt = document.createElement("option");
        // Capitalize for display
        opt.value = val;
        opt.textContent = val.charAt(0).toUpperCase() + val.slice(1);
        select.appendChild(opt);
    });
}

// ========== SCHOLARSHIP TABLE FILTER ==========
function filterScholarshipTable() {
    const search = (document.getElementById("scholarshipSearch")?.value || "").toLowerCase();
    const status = document.getElementById("scholarshipStatusFilter")?.value || "";
    universalFilter("scholarshipTable", "scholarshipCount", [
        { attr: "status", value: status }
    ], search);
}

// ========== PENDING APPLICATIONS TABLE FILTER ==========
function filterPendingTable() {
    const search = (document.getElementById("pendingSearch")?.value || "").toLowerCase();
    const course = document.getElementById("pendingCourseFilter")?.value || "";
    universalFilter("applicationTable", "pendingCount", [
        { attr: "course", value: course }
    ], search);
}

// ========== ALL APPLICATIONS TABLE FILTER ==========
function filterAllAppsTable() {
    const search = (document.getElementById("allAppsSearch")?.value || "").toLowerCase();
    const status = document.getElementById("allAppsStatusFilter")?.value || "";
    const course = document.getElementById("allAppsCourseFilter")?.value || "";
    universalFilter("allAppsTable", "allAppsCount", [
        { attr: "status", value: status },
        { attr: "course", value: course }
    ], search);
}

function clearAllAppsFilters() {
    const s = document.getElementById("allAppsSearch"); if (s) s.value = "";
    const st = document.getElementById("allAppsStatusFilter"); if (st) st.value = "";
    const c = document.getElementById("allAppsCourseFilter"); if (c) c.value = "";
    filterAllAppsTable();
}

// ========== SCHOLARS TABLE FILTER ==========
function filterScholarsTable() {
    const search = (document.getElementById("scholarsSearch")?.value || "").toLowerCase();
    const status = document.getElementById("scholarsStatusFilter")?.value || "";
    const course = document.getElementById("scholarsCourseFilter")?.value || "";
    const scholarship = document.getElementById("scholarsScholarshipFilter")?.value || "";
    universalFilter("scholarsTable", "scholarsCount", [
        { attr: "status", value: status },
        { attr: "course", value: course },
        { attr: "scholarship", value: scholarship }
    ], search);
}

function clearScholarsFilters() {
    const s = document.getElementById("scholarsSearch"); if (s) s.value = "";
    const st = document.getElementById("scholarsStatusFilter"); if (st) st.value = "";
    const c = document.getElementById("scholarsCourseFilter"); if (c) c.value = "";
    const sc = document.getElementById("scholarsScholarshipFilter"); if (sc) sc.value = "";
    filterScholarsTable();
}

// --- ACTION FUNCTIONS ---
function saveChanges() {
   /* console.log("clicked!");
    if (!currentRowEditing) {
        console.log("no row selected");
        return
    }
     console.log(currentRowEditing)
    //const row = button.closest('tr');
    //console.log(row);
    const cells = currentRowEditing.querySelectorAll("td"); //null
    console.log(row);
    //const cells = currentRowEditing.querySelectorAll("td"); //null
    console.log("cells:" ,cells);
    cells[0].querySelector("strong").textContent=document.getElementById("edit-name").value;
    cells[0].querySelector("small").textContent=document.getElementById("edit-desc").value;

    allFields.forEach((td,i)=>{
        if (i>=allFields.length) return;
        console.log(td);

        const input=document.getElementById('edit-'+ td);
        console.log(input);

        if (!input) return;
        let value = input.value;

        if (td ==="amount"){
            value=value.replace(/[₱,]/g,"");
            console.log(value);
                }

        cells[i + 1].textContent = value;
        console.log(value);
    });*/
    
    document.getElementById('editModal').style.display = 'none';
    currentRowEditing=null;
        }

//application buttons - now handled by filterPendingTable() above
function filterTable() {
    // Legacy compatibility - redirect to new function
    filterPendingTable();
}  

function menuToggle()  { 
     document.getElementById("profileMenu").style.display="block";

    
}

function deleteModal(button) { 
    rowTable = button.closest('tr');
    const name = rowTable.cells[0].querySelector('strong').textContent.trim();
    document.getElementById("deleteName").textContent = name;
    document.getElementById('deleteModal').style.display = 'flex';
}

function confirmDel(){
    if (!rowTable){
        rowTable.remove();
        rowTable=null;
    }
   // const row = button.closest('tr');
     rowTable.remove();
     document.getElementById("deleteModal").style.display="none";
}


function evaluation(button){
    const row = button.closest('tr');
       
   // const cells = row.querySelectorAll("td");
   // console.log(cells);
   
    const name = row.querySelector("strong").textContent;
    console.log(name);


    document.getElementById('evaluationModal').style.display="flex";

}
function openEval(id){
    document.getElementById("evaluationModal" + id).style.display = "flex";
}

function cancelEval(id){
    document.getElementById("evaluationModal" + id).style.display = "none";
}
function cancelEval(id){
    document.getElementById("evaluationModal" + id).style.display="none";
}
function cancelDel(id) {
    document.getElementById("deleteModal" + id).style.display = "none";
}

 
function addCriteriaRow(name = "", percent = "") { 
  const tbody = document.getElementById("criteriaTable").querySelector("tbody"); 
 
  const tr = document.createElement("tr"); 
  tr.setAttribute("data-id", criteriaCount); 
 
  tr.innerHTML = ` 
    <td><input type="text" class="criteria-name" placeholder="Criteria" 
value="${name}"></td> 
    <td><input type="number" class="criteria-percent" min="0" max="100" 
value="${percent}"></td> 
    <td><button type="button" 
onclick="removeCriteriaRow(${criteriaCount})">
❌
</button></td> 
  `; 
 
  tbody.appendChild(tr); 
  const percentInput = tr.querySelector(".criteria-percent"); 
  percentInput.addEventListener("input", updateCriteriaTotal); 
 
  criteriaCount++; 
  updateCriteriaTotal(); 
} 
 
function removeCriteriaRow(id) { 
  const tbody = document.getElementById("criteriaTable").querySelector("tbody"); 
  const row = tbody.querySelector(`tr[data-id='${id}']`); 
  if (row) row.remove(); 
  updateCriteriaTotal(); 
} 
 
function updateCriteriaTotal() { 
  const percentInputs = document.querySelectorAll(".criteria-percent"); 
  let total = 0; 
 
  percentInputs.forEach(input => { 
    const val = parseFloat(input.value); 
    if (!isNaN(val)) total += val; 
  });       
 
  document.getElementById("criteriaTotal").textContent = total; 
   if (total !== 100) { 
    document.getElementById("criteriaTotal").style.color = "red"; 
  } else { 
    document.getElementById("criteriaTotal").style.color = "green"; 
  } 
} 

function menuToggle() {
   // document.getElementById("profileMenu").style.display="block";
   // profileMenu.style.display = profileMenu.style.display === "block" ? "none" : "block"; 
    document.getElementById("profileMenu").classList.toggle("show");
}
window.onclick=function(event){
    if(!event.target.matches('.drop-btn')){
        var dropdowns = document.getElementsByClassName("profile-menu");
       var i;
       for (i=0;i<dropdowns.length;i++){
        var openD=dropdowns[i];
        if (openD.classList.contains('show')){
            openD.classList.remove('show');
        }}
    }
}


document.addEventListener('click', function (event) {
    // Check if the clicked element has the class 'close-modal'
    if (event.target.classList.contains('cancel-button')) {
        const modal = event.target.closest('.modal');
        if (modal) {
            modal.style.display = 'none'; // Or use modal.classList.remove('show')
        }
    }
});
    
function closeMenu (){
    document.getElementById("profileMenu").style.display="none";
}

document.onclick = function (event ){
    const menu = document.getElementById("profileMenu");
    const btn = document.getElementById("profileIcon");

    if (menu.contains(event.target) && ! btn.contains (event.target)){
        menu.style.display="none";
    }
}



const photoInput = document.getElementById('photoInput');
const preview = document.getElementById('preview');
const placeholder = document.getElementById('placeholder');

function applyAdminPhoto(path) {
    if (!preview || !placeholder) return;
    if (path) {
        preview.src = path.startsWith('/') ? path : ('/' + path);
        preview.style.display = "block";
        placeholder.style.display = "none";
    } else {
        preview.style.display = "none";
        placeholder.style.display = "flex";
    }
}

function loadAdminPhoto() {
    fetch('/api/admin/photo')
        .then(r => r.json())
        .then(data => {
            if (data.success && data.photo_path) {
                applyAdminPhoto(data.photo_path);
            }
        })
        .catch(() => {});
}

if (photoInput) {
photoInput.addEventListener('change', function() {
    const file = this.files[0];

    if (file) {
        const reader = new FileReader();
        reader.onload = function(e) {
            preview.src = e.target.result;
            preview.style.display = "block";
            placeholder.style.display = "none";
        }
        reader.readAsDataURL(file);

        const fd = new FormData();
        fd.append('photo', file);
        fetch('/api/admin/photo', { method: 'POST', body: fd })
            .then(r => r.json())
            .then(data => {
                if (data.success && data.photo_path) {
                    applyAdminPhoto(data.photo_path);
                }
            })
            .catch(() => {});
    }
});

loadAdminPhoto();
}

// ========== AHP Weight Sliders ==========
let editCustomCriteriaCounter = 0;

function addEditCustomCriteria(btn) {
    editCustomCriteriaCounter++;
    const section = btn.closest('.criteria-weights-section');
    const container = section.querySelector('.editCustomCriteriaList');
    const id = 'edit_custom_criteria_' + editCustomCriteriaCounter;

    const div = document.createElement('div');
    div.className = 'slider-group edit-custom-criteria-item';
    div.id = id;
    div.style.cssText = 'position:relative; border:1px solid #e5e5e5; border-radius:8px; padding:12px; margin-top:10px; background:#fff;';
    div.innerHTML = `
      <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
        <input type="text" class="edit-custom-criteria-name form-input" placeholder="Criteria name (e.g. Leadership)"
          style="flex:1; padding:5px 10px; font-size:0.85rem; margin-right:10px;" oninput="updateEditWeights(this)" />
        <button type="button" onclick="removeEditCustomCriteria('${id}', this)"
          style="background:var(--accent-red); color:#fff; border:none; border-radius:4px; padding:4px 10px; cursor:pointer; font-size:0.8rem;">
          ✕ Remove
        </button>
      </div>
      <label style="font-size:0.85rem;">Weight: <span class="slider-val">0</span>%</label>
      <input type="range" class="weight-slider edit-custom-weight-slider" min="0" max="100" value="0"
        oninput="updateEditWeights(this)" style="width:100%;" />
    `;

    container.appendChild(div);
    if (typeof lucide !== 'undefined') lucide.createIcons();
    updateEditWeightsFromSection(section);
}

function removeEditCustomCriteria(id, btn) {
    const section = btn.closest('.criteria-weights-section');
    const el = document.getElementById(id);
    if (el) el.remove();
    if (section) updateEditWeightsFromSection(section);
}

function updateEditWeights(input) {
    const section = input.closest('.criteria-weights-section');
    if (section) updateEditWeightsFromSection(section);
}

function updateEditWeightsFromSection(section) {
    if (!section) return;

    // Sum default sliders
    const defaultSliders = section.querySelectorAll(':scope > .slider-group .weight-slider');
    let total = 0;
    defaultSliders.forEach(slider => {
        const val = parseInt(slider.value) || 0;
        total += val;
        const label = slider.closest('.slider-group').querySelector('.slider-val');
        if (label) label.textContent = val;
    });

    // Sum custom sliders + build JSON
    const customItems = section.querySelectorAll('.edit-custom-criteria-item');
    const customWeights = {};
    customItems.forEach(item => {
        const nameInput = item.querySelector('.edit-custom-criteria-name');
        const slider = item.querySelector('.edit-custom-weight-slider');
        const valLabel = item.querySelector('.slider-val');
        const val = parseInt(slider.value) || 0;
        if (valLabel) valLabel.textContent = val;
        total += val;
        const name = (nameInput.value || '').trim();
        if (name) {
            customWeights[name] = val;
        }
    });

    // Store custom weights JSON
    const hiddenInput = section.querySelector('.editCustomWeightsInput');
    if (hiddenInput) hiddenInput.value = JSON.stringify(customWeights);

    // Update total display
    const totalEl = section.querySelector('.editWeightTotalDisplay');
    const warningEl = section.querySelector('.editWeightWarning');
    const saveBtn = section.closest('.modal-content')?.querySelector('.editSaveBtn');

    if (totalEl) {
        totalEl.textContent = total;
        totalEl.style.color = (total === 100) ? 'var(--accent-green)' : 'var(--accent-red)';
    }

    if (total === 100) {
        if (warningEl) warningEl.style.display = 'none';
        if (saveBtn) {
            saveBtn.disabled = false;
            saveBtn.style.opacity = '1';
            saveBtn.style.cursor = 'pointer';
            saveBtn.style.pointerEvents = 'auto';
            saveBtn.title = '';
        }
    } else {
        if (warningEl) {
            warningEl.style.display = 'block';
            if (total > 100) {
                warningEl.innerHTML = '&#9888; Total is ' + total + '% — exceeds 100%. Remove or reduce weights.';
            } else {
                warningEl.innerHTML = '&#9888; Total is ' + total + '% — must equal exactly 100% to save.';
            }
        }
        if (saveBtn) {
            saveBtn.disabled = true;
            saveBtn.style.opacity = '0.4';
            saveBtn.style.cursor = 'not-allowed';
            saveBtn.style.pointerEvents = 'none';
            saveBtn.title = 'Total weight must equal 100%';
        }
    }
}

function updateWeightSliders(input) {
    // Delegate to the new edit weights handler
    updateEditWeights(input);
}

// ========== Score Breakdown Modal ==========
function showBreakdown(appId) {
    const modal = document.getElementById('breakdownModal' + appId);
    if (modal) {
        modal.style.display = 'flex';
    }
}

function closeBreakdown(appId) {
    const modal = document.getElementById('breakdownModal' + appId);
    if (modal) {
        modal.style.display = 'none';
    }
}

// ========== Report Table Filter ==========
function filterReportTable() {
    const search = (document.getElementById("searchInput")?.value || "").toLowerCase();
    const statusSel = document.getElementById("statusFilter")?.value || "";
    const courseSel = document.getElementById("reportCourseFilter")?.value || "";
    const scholarshipSel = document.getElementById("reportScholarshipFilter")?.value || "";
    universalFilter("reportTable", "reportCount", [
        { attr: "status", value: statusSel },
        { attr: "course", value: courseSel },
        { attr: "scholarship", value: scholarshipSel }
    ], search);
}

/**
 * Export the currently visible rows in the report table to PDF or Excel.
 * If no filters/search are applied, falls back to exporting all rows.
 * @param {"pdf"|"excel"} format
 */
function exportReport(format) {
    const table = document.getElementById("reportTable");
    if (!table) {
        return;
    }

    const search = (document.getElementById("searchInput")?.value || "").trim();
    const statusSel = document.getElementById("statusFilter")?.value || "";
    const courseSel = document.getElementById("reportCourseFilter")?.value || "";
    const scholarshipSel = document.getElementById("reportScholarshipFilter")?.value || "";

    const hasFilters =
        (search && search.length > 0) ||
        statusSel ||
        courseSel ||
        scholarshipSel;

    // If there are no active filters/search, use the original full export endpoints.
    if (!hasFilters) {
        const url = format === "pdf" ? "/export/pdf" : "/export/excel";
        window.location.href = url;
        return;
    }

    const rows = table.querySelectorAll("tbody tr[data-name]");
    const ids = [];

    rows.forEach(row => {
        if (row.style.display === "none") {
            return;
        }
        const firstCell = row.querySelector("td");
        if (!firstCell) return;
        const idText = (firstCell.textContent || "").trim();
        if (idText) {
            ids.push(idText);
        }
    });

    const url = format === "pdf" ? "/export/pdf" : "/export/excel";

    const form = document.createElement("form");
    form.method = "POST";
    form.action = url;

    const input = document.createElement("input");
    input.type = "hidden";
    input.name = "ids";
    input.value = ids.join(",");
    form.appendChild(input);

    document.body.appendChild(form);
    form.submit();
    document.body.removeChild(form);
}

function clearReportFilters() {
    const s = document.getElementById("searchInput"); if (s) s.value = "";
    const st = document.getElementById("statusFilter"); if (st) st.value = "";
    const c = document.getElementById("reportCourseFilter"); if (c) c.value = "";
    const sc = document.getElementById("reportScholarshipFilter"); if (sc) sc.value = "";
    filterReportTable();
}

function populateScholarshipFilterFromApi(selectId, defaultLabel) {
    const select = document.getElementById(selectId);
    if (!select) return;
    fetch('/api/scholarships')
        .then(r => r.json())
        .then(data => {
            if (!data.success || !Array.isArray(data.scholarships)) return;
            const names = data.scholarships
                .map(s => (s.name || '').trim())
                .filter(Boolean)
                .sort((a, b) => a.localeCompare(b));
            const unique = Array.from(new Set(names));
            const current = select.value || "";
            select.innerHTML = `<option value="">${defaultLabel}</option>`;
            unique.forEach(name => {
                const opt = document.createElement('option');
                opt.value = name;
                opt.textContent = name;
                select.appendChild(opt);
            });
            if (current && unique.includes(current)) {
                select.value = current;
            }
        })
        .catch(() => {});
}

// Close modals on overlay click
document.addEventListener('click', function(e) {
    if (e.target.classList.contains('modal-overlay')) {
        e.target.style.display = 'none';
    }
});

// ========== INITIALIZE ALL FILTERS ON PAGE LOAD ==========
document.addEventListener('DOMContentLoaded', function() {
    const hashPage = (window.location.hash || '').replace('#', '').trim();
    if (hashPage && document.getElementById('page-' + hashPage)) {
        showPage(hashPage);
    }

    // Populate dynamic dropdowns from table data
    populateFilterDropdown("scholarshipTable", "scholarshipStatusFilter", "status", "All Status");
    populateFilterDropdown("applicationTable", "pendingCourseFilter", "course", "All Courses");
    populateFilterDropdown("allAppsTable", "allAppsStatusFilter", "status", "All Status");
    populateFilterDropdown("allAppsTable", "allAppsCourseFilter", "course", "All Courses");
    populateFilterDropdown("scholarsTable", "scholarsStatusFilter", "status", "All Status");
    populateFilterDropdown("scholarsTable", "scholarsCourseFilter", "course", "All Courses");
    populateFilterDropdown("scholarsTable", "scholarsScholarshipFilter", "scholarship", "All Scholarships");
    populateFilterDropdown("reportTable", "reportCourseFilter", "course", "All Courses");
    populateFilterDropdown("reportTable", "reportScholarshipFilter", "scholarship", "All Scholarships");
    populateScholarshipFilterFromApi("reportScholarshipFilter", "All Scholarships");

    // Run initial filter to set counts
    filterScholarshipTable();
    filterPendingTable();
    filterAllAppsTable();
    filterScholarsTable();
    filterReportTable();
});

