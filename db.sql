CREATE DATABASE IF NOT EXISTS turnos_profesores CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE turnos_profesores;

CREATE TABLE IF NOT EXISTS usuarios (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL,
    email VARCHAR(120) NOT NULL UNIQUE,
    password VARCHAR(100) NOT NULL
);

INSERT INTO usuarios (nombre, email, password) VALUES
('Administrador', 'admin@admin.com', 'admin123');

CREATE TABLE IF NOT EXISTS profesores (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(100) NOT NULL
);

CREATE TABLE IF NOT EXISTS materias (
    id INT AUTO_INCREMENT PRIMARY KEY,
    nombre VARCHAR(120) NOT NULL,
    profesor_id INT NOT NULL,
    modulos_semanales TINYINT NOT NULL DEFAULT 2,
    FOREIGN KEY (profesor_id) REFERENCES profesores(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS disponibilidades (
    id INT AUTO_INCREMENT PRIMARY KEY,
    profesor_id INT NOT NULL,
    dia_semana TINYINT NOT NULL, -- 1=Lunes ... 5=Viernes
    modulo TINYINT NOT NULL,     -- 1..6 (18 a 22)
    UNIQUE KEY u_prof_dia_mod (profesor_id, dia_semana, modulo),
    FOREIGN KEY (profesor_id) REFERENCES profesores(id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS turnos (
    id INT AUTO_INCREMENT PRIMARY KEY,
    profesor_id INT NOT NULL,
    materia_id INT NOT NULL,
    dia_semana TINYINT NOT NULL,
    modulo TINYINT NOT NULL,
    FOREIGN KEY (profesor_id) REFERENCES profesores(id) ON DELETE CASCADE,
    FOREIGN KEY (materia_id) REFERENCES materias(id) ON DELETE CASCADE,
    UNIQUE KEY u_prof_dia_mod_turno (profesor_id, dia_semana, modulo)
) ENGINE=InnoDB;
