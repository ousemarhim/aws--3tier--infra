variable "region" {
  description = "Region AWS de deploiement"
  type        = string
  default     = "us-east-1" # Learner Lab : us-east-1 ou us-west-2 uniquement
}

variable "project" {
  description = "Prefixe utilise pour nommer les ressources"
  type        = string
  default     = "univ-courses"
}

variable "vpc_cidr" {
  type    = string
  default = "10.0.0.0/16"
}

variable "public_subnet_cidrs" {
  type    = list(string)
  default = ["10.0.1.0/24", "10.0.2.0/24"]
}

variable "app_subnet_cidrs" {
  type    = list(string)
  default = ["10.0.11.0/24", "10.0.12.0/24"]
}

variable "data_subnet_cidrs" {
  type    = list(string)
  default = ["10.0.21.0/24", "10.0.22.0/24"]
}

variable "single_nat_gateway" {
  description = "true = une seule NAT Gateway (moins cher, pour les tests) ; false = une par AZ (HA complete)"
  type        = bool
  default     = true
}

variable "instance_type" {
  type    = string
  default = "t3.micro"
}

variable "asg_min" {
  type    = number
  default = 2
}

variable "asg_desired" {
  type    = number
  default = 2
}

variable "asg_max" {
  type    = number
  default = 4
}

variable "cpu_target" {
  description = "Cible de CPU moyen (%) pour l'Auto Scaling"
  type        = number
  default     = 50
}

variable "db_name" {
  type    = string
  default = "university"
}

variable "db_username" {
  type    = string
  default = "admin"
}

variable "db_password" {
  description = "Mot de passe RDS (8+ caracteres, sans ' \" / @ ni espace)"
  type        = string
  sensitive   = true
}

variable "db_instance_class" {
  type    = string
  default = "db.t3.micro"
}

variable "db_backup_retention" {
  description = "Jours de sauvegarde automatique (mettre 1 si compte Free Tier restreint)"
  type        = number
  default     = 1
}

variable "cache_node_type" {
  type    = string
  default = "cache.t3.micro"
}

variable "azs" {
  description = "Zones de disponibilite (codees en dur : DescribeAvailabilityZones est interdit en Learner Lab)"
  type        = list(string)
  default     = ["us-east-1a", "us-east-1b"]
}

variable "instance_profile_name" {
  description = "Instance profile IAM existant (Learner Lab ne permet pas de creer des roles)"
  type        = string
  default     = "LabInstanceProfile"
}

variable "ami_id" {
  description = "ID de l'AMI Amazon Linux 2023 (x86_64) de la region choisie. A copier depuis la console EC2 > Launch instance (DescribeImages est interdit en Learner Lab)"
  type        = string
}
