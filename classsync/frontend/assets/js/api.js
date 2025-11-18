// API Configuration and Helper Functions for ClassSync

const API_BASE_URL = window.location.hostname === 'localhost'
    ? 'http://localhost/classsync/backend/api'
    : '/backend/api';

// API Helper Class
class API {
    static async request(endpoint, options = {}) {
        const url = `${API_BASE_URL}/${endpoint}`;

        const config = {
            method: options.method || 'GET',
            headers: {
                'Content-Type': 'application/json',
                ...options.headers
            },
            credentials: 'include',
            ...options
        };

        if (options.body && typeof options.body === 'object') {
            config.body = JSON.stringify(options.body);
        }

        try {
            const response = await fetch(url, config);
            const data = await response.json();

            if (!response.ok) {
                throw new Error(data.message || 'Request failed');
            }

            return data;
        } catch (error) {
            console.error('API Error:', error);
            throw error;
        }
    }

    // Auth endpoints
    static async login(email, password) {
        return this.request('auth.php?action=login', {
            method: 'POST',
            body: { email, password }
        });
    }

    static async logout() {
        return this.request('auth.php?action=logout', {
            method: 'POST'
        });
    }

    static async checkSession() {
        return this.request('auth.php?action=check');
    }

    // Students endpoints
    static async getStudents(class_id = null) {
        const params = class_id ? `&class_id=${class_id}` : '';
        return this.request(`students.php?action=list${params}`);
    }

    static async getStudentDetails(id) {
        return this.request(`students.php?action=details&id=${id}`);
    }

    static async getStudentAttendance(id, months = 6) {
        return this.request(`students.php?action=attendance&id=${id}&months=${months}`);
    }

    static async getStudentQR(id) {
        return this.request(`students.php?action=qr&id=${id}`);
    }

    static async createStudent(data) {
        return this.request('students.php?action=create', {
            method: 'POST',
            body: data
        });
    }

    static async updateStudent(id, data) {
        return this.request('students.php?action=update', {
            method: 'PUT',
            body: { id, ...data }
        });
    }

    static async deleteStudent(id) {
        return this.request(`students.php?action=delete&id=${id}`, {
            method: 'DELETE'
        });
    }

    // Teachers endpoints
    static async getTeachers() {
        return this.request('teachers.php?action=list');
    }

    static async getTeacherDetails(id) {
        return this.request(`teachers.php?action=details&id=${id}`);
    }

    static async createTeacher(data) {
        return this.request('teachers.php?action=create', {
            method: 'POST',
            body: data
        });
    }

    static async updateTeacher(id, data) {
        return this.request('teachers.php?action=update', {
            method: 'PUT',
            body: { id, ...data }
        });
    }

    static async deleteTeacher(id) {
        return this.request(`teachers.php?action=delete&id=${id}`, {
            method: 'DELETE'
        });
    }

    // Classes endpoints
    static async getClasses() {
        return this.request('classes.php?action=list');
    }

    static async getTeacherClasses() {
        return this.request('classes.php?action=teacher');
    }

    static async getClassDetails(id) {
        return this.request(`classes.php?action=details&id=${id}`);
    }

    static async createClass(data) {
        return this.request('classes.php?action=create', {
            method: 'POST',
            body: data
        });
    }

    static async updateClass(id, data) {
        return this.request('classes.php?action=update', {
            method: 'PUT',
            body: { id, ...data }
        });
    }

    static async deleteClass(id) {
        return this.request(`classes.php?action=delete&id=${id}`, {
            method: 'DELETE'
        });
    }

    static async generateClassQR(class_id) {
        return this.request('classes.php?action=generate-qr', {
            method: 'POST',
            body: { class_id }
        });
    }

    // Attendance endpoints
    static async getClassAttendance(class_id, date = null) {
        const dateParam = date ? `&date=${date}` : '';
        return this.request(`attendance.php?action=class&class_id=${class_id}${dateParam}`);
    }

    static async markAttendance(data) {
        return this.request('attendance.php?action=mark', {
            method: 'POST',
            body: data
        });
    }

    static async scanQRAttendance(qr_code_data, class_id) {
        return this.request('attendance.php?action=scan', {
            method: 'POST',
            body: { qr_code_data, class_id }
        });
    }

    static async bulkMarkAttendance(attendances, date = null) {
        return this.request('attendance.php?action=bulk', {
            method: 'POST',
            body: { attendances, date }
        });
    }

    static async getAttendanceReport(class_id, start_date, end_date) {
        return this.request(
            `attendance.php?action=report&class_id=${class_id}&start_date=${start_date}&end_date=${end_date}`
        );
    }

    static async getAttendanceStats() {
        return this.request('attendance.php?action=stats');
    }
}

// Utility Functions
const Utils = {
    showAlert(message, type = 'info') {
        const alertDiv = document.createElement('div');
        alertDiv.className = `alert alert-${type}`;
        alertDiv.textContent = message;

        const container = document.querySelector('.container') || document.body;
        container.insertBefore(alertDiv, container.firstChild);

        setTimeout(() => alertDiv.remove(), 5000);
    },

    showLoading(element) {
        element.innerHTML = '<div class="spinner"></div>';
    },

    hideLoading(element) {
        const spinner = element.querySelector('.spinner');
        if (spinner) spinner.remove();
    },

    formatDate(dateString) {
        const date = new Date(dateString);
        return date.toLocaleDateString('en-US', {
            year: 'numeric',
            month: 'short',
            day: 'numeric'
        });
    },

    formatDateTime(dateString) {
        const date = new Date(dateString);
        return date.toLocaleString('en-US', {
            year: 'numeric',
            month: 'short',
            day: 'numeric',
            hour: '2-digit',
            minute: '2-digit'
        });
    },

    getMonthName(monthNumber) {
        const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
                       'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return months[monthNumber - 1];
    },

    downloadFile(data, filename, type = 'text/csv') {
        const blob = new Blob([data], { type });
        const url = window.URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = filename;
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
        window.URL.revokeObjectURL(url);
    },

    exportToCSV(data, filename) {
        const csv = this.convertToCSV(data);
        this.downloadFile(csv, filename, 'text/csv');
    },

    convertToCSV(data) {
        if (!data || !data.length) return '';

        const headers = Object.keys(data[0]);
        const csvRows = [];

        csvRows.push(headers.join(','));

        for (const row of data) {
            const values = headers.map(header => {
                const value = row[header];
                return `"${value}"`;
            });
            csvRows.push(values.join(','));
        }

        return csvRows.join('\n');
    },

    openModal(modalId) {
        const modal = document.getElementById(modalId);
        if (modal) modal.classList.add('active');
    },

    closeModal(modalId) {
        const modal = document.getElementById(modalId);
        if (modal) modal.classList.remove('active');
    }
};

// Theme Management
const ThemeManager = {
    init() {
        const theme = localStorage.getItem('theme') || 'light';
        this.setTheme(theme);

        const toggleBtn = document.getElementById('theme-toggle');
        if (toggleBtn) {
            toggleBtn.addEventListener('click', () => this.toggleTheme());
        }
    },

    setTheme(theme) {
        document.documentElement.setAttribute('data-theme', theme);
        localStorage.setItem('theme', theme);

        const toggleBtn = document.getElementById('theme-toggle');
        if (toggleBtn) {
            toggleBtn.textContent = theme === 'dark' ? '☀️' : '🌙';
        }
    },

    toggleTheme() {
        const currentTheme = document.documentElement.getAttribute('data-theme');
        const newTheme = currentTheme === 'dark' ? 'light' : 'dark';
        this.setTheme(newTheme);
    }
};

// Session Management
const SessionManager = {
    async checkAuth() {
        try {
            const response = await API.checkSession();
            return response.data;
        } catch (error) {
            return null;
        }
    },

    async requireAuth(allowedRoles = []) {
        const user = await this.checkAuth();

        if (!user) {
            window.location.href = '/frontend/login.html';
            return null;
        }

        if (allowedRoles.length > 0 && !allowedRoles.includes(user.role)) {
            Utils.showAlert('You do not have permission to access this page', 'danger');
            setTimeout(() => {
                window.location.href = this.getRoleHomePage(user.role);
            }, 2000);
            return null;
        }

        return user;
    },

    getRoleHomePage(role) {
        const pages = {
            admin: '/frontend/admin/dashboard.html',
            teacher: '/frontend/teacher/dashboard.html',
            student: '/frontend/student/dashboard.html'
        };
        return pages[role] || '/frontend/login.html';
    },

    async logout() {
        try {
            await API.logout();
            window.location.href = '/frontend/login.html';
        } catch (error) {
            Utils.showAlert('Logout failed', 'danger');
        }
    }
};

// Initialize theme on page load
document.addEventListener('DOMContentLoaded', () => {
    ThemeManager.init();
});
